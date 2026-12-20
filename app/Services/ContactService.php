<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

/** A member's own contacts. Every query is limited to the owner's rows. */
final class ContactService
{
    public const FIELDS = ['name', 'email', 'phone', 'company', 'title', 'address', 'notes'];
    public const MAX_CONTACTS = 5000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId, string $search = '', bool $favoritesOnly = false, int $limit = 500): array
    {
        $sql = 'SELECT * FROM contacts WHERE user_id = :user_id';
        $params = ['user_id' => $userId];
        if (trim($search) !== '') {
            $sql .= " AND (LOWER(name) LIKE :q OR LOWER(COALESCE(email, '')) LIKE :q2 OR LOWER(COALESCE(company, '')) LIKE :q3 OR COALESCE(phone, '') LIKE :q4)";
            $like = '%' . mb_strtolower(trim($search)) . '%';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => '%' . trim($search) . '%'];
        }
        if ($favoritesOnly) {
            $sql .= ' AND favorite = 1';
        }
        $statement = $this->pdo->prepare($sql . ' ORDER BY favorite DESC, LOWER(name) LIMIT ' . max(1, min(5000, $limit)));
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(int $userId, int $contactId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contacts WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $contactId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** Creates or updates a contact. Returns its id. */
    public function save(int $userId, array $input, ?int $contactId = null): int
    {
        $values = $this->clean($input);
        $values['member_user_id'] = $this->memberFor($userId, $values['email']);
        $now = gmdate('Y-m-d H:i:s');
        if ($contactId !== null) {
            if ($this->find($userId, $contactId) === null) {
                throw new InvalidArgumentException('That contact is not available.');
            }
            $set = implode(', ', array_map(static fn (string $f): string => $f . ' = :' . $f, array_keys($values)));
            $this->pdo->prepare('UPDATE contacts SET ' . $set . ', updated_at = :updated_at WHERE id = :id AND user_id = :user_id')
                ->execute($values + ['updated_at' => $now, 'id' => $contactId, 'user_id' => $userId]);

            return $contactId;
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE user_id = :user_id');
        $count->execute(['user_id' => $userId]);
        if ((int) $count->fetchColumn() >= self::MAX_CONTACTS) {
            throw new InvalidArgumentException('You can keep up to ' . number_format(self::MAX_CONTACTS) . ' contacts.');
        }
        $columns = array_keys($values);
        $this->pdo->prepare('INSERT INTO contacts (user_id, ' . implode(', ', $columns) . ', favorite, created_at, updated_at)
            VALUES (:user_id, :' . implode(', :', $columns) . ', 0, :now, :now2)')
            ->execute($values + ['user_id' => $userId, 'now' => $now, 'now2' => $now]);

        return (int) $this->pdo->lastInsertId();
    }

    public function setFavorite(int $userId, int $contactId, bool $favorite): void
    {
        $this->pdo->prepare('UPDATE contacts SET favorite = :favorite WHERE id = :id AND user_id = :user_id')
            ->execute(['favorite' => $favorite ? 1 : 0, 'id' => $contactId, 'user_id' => $userId]);
    }

    public function delete(int $userId, int $contactId): void
    {
        $this->pdo->prepare('DELETE FROM contacts WHERE id = :id AND user_id = :user_id')->execute(['id' => $contactId, 'user_id' => $userId]);
    }

    /** Adds every team member not already in the member's contacts. Returns how many were added. */
    public function addTeam(int $userId): int
    {
        $added = 0;
        foreach ((new TeamService($this->pdo))->membersForUser($userId) as $member) {
            $exists = $this->pdo->prepare('SELECT 1 FROM contacts WHERE user_id = :user_id AND LOWER(email) = :email');
            $exists->execute(['user_id' => $userId, 'email' => mb_strtolower((string) $member['email'])]);
            if ($exists->fetchColumn() === false) {
                $this->save($userId, ['name' => trim($member['first_name'] . ' ' . $member['last_name']), 'email' => $member['email'], 'company' => 'Team']);
                $added++;
            }
        }

        return $added;
    }

    /** Imports contacts from a vCard (.vcf) file. Returns how many were added. */
    public function importVcard(int $userId, string $vcard): int
    {
        $vcard = preg_replace("/\r?\n[ \t]/", '', $vcard) ?? $vcard; // unfold long lines
        $added = 0;
        preg_match_all('/BEGIN:VCARD(.*?)END:VCARD/si', $vcard, $cards);
        foreach ($cards[1] as $card) {
            $field = static function (string $name) use ($card): string {
                return preg_match('/^' . $name . '(?:;[^:\r\n]*)?:(.*)$/mi', $card, $m) === 1 ? trim(str_replace(['\\,', '\\;', '\\n'], [',', ';', "\n"], $m[1])) : '';
            };
            $name = $field('FN');
            if ($name === '') {
                $parts = explode(';', $field('N'));
                $name = trim(($parts[1] ?? '') . ' ' . ($parts[0] ?? ''));
            }
            if ($name === '') {
                continue;
            }
            try {
                $this->save($userId, ['name' => $name, 'email' => $field('EMAIL'), 'phone' => $field('TEL'),
                    'company' => explode(';', $field('ORG'))[0], 'title' => $field('TITLE'), 'notes' => $field('NOTE')]);
                $added++;
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($added >= 1000) {
                break;
            }
        }

        return $added;
    }

    public function exportVcard(int $userId): string
    {
        $escape = static fn (?string $v): string => str_replace([',', ';', "\n"], ['\\,', '\\;', '\\n'], (string) $v);
        $out = '';
        foreach ($this->list($userId, '', false, 5000) as $c) {
            $out .= "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:" . $escape($c['name']) . "\r\n";
            foreach (['EMAIL' => 'email', 'TEL' => 'phone', 'ORG' => 'company', 'TITLE' => 'title', 'NOTE' => 'notes'] as $key => $field) {
                if (($c[$field] ?? '') !== '' && $c[$field] !== null) {
                    $out .= $key . ':' . $escape($c[$field]) . "\r\n";
                }
            }
            $out .= "END:VCARD\r\n";
        }

        return $out;
    }

    private function clean(array $input): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            $max = $field === 'notes' ? 2000 : 200;
            if (mb_strlen($value) > $max || ($field !== 'notes' && $field !== 'address' && preg_match('/[\x00-\x1F\x7F]/', $value) === 1)) {
                throw new InvalidArgumentException(ucfirst($field) . ' is too long or has characters that are not allowed.');
            }
            $values[$field] = $value === '' ? null : $value;
        }
        if ($values['name'] === null) {
            throw new InvalidArgumentException('Add a name for the contact.');
        }
        if ($values['email'] !== null) {
            $values['email'] = mb_strtolower($values['email']);
            if (filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('That email address does not look right.');
            }
        }
        if ($values['phone'] !== null && preg_match('/\A[0-9+().\-\s x]{3,40}\z/i', $values['phone']) !== 1) {
            throw new InvalidArgumentException('Phone numbers can use digits, spaces, +, -, ( ) and x.');
        }

        return $values;
    }

    /** The ONSLO team member with this email, if they are on the owner's team (so they can be messaged). */
    private function memberFor(int $userId, ?string $email): ?int
    {
        if ($email === null) {
            return null;
        }
        foreach ((new TeamService($this->pdo))->membersForUser($userId) as $member) {
            if (mb_strtolower((string) $member['email']) === $email) {
                return (int) $member['id'];
            }
        }

        return null;
    }
}
