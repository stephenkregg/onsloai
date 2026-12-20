<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

/** Assistant projects: named groups of chats that members create, rename and delete. */
final class AssistantProjectService
{
    public const MAX_PROJECTS = 100;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{id: int, name: string, chats: int}> */
    public function forUser(int $userId): array
    {
        try {
            $statement = $this->pdo->prepare(
                'SELECT p.id, p.name, COUNT(c.id) AS chats FROM ai_projects p
                 LEFT JOIN ai_conversations c ON c.project_id = p.id AND c.user_id = p.user_id
                 WHERE p.user_id = :user_id GROUP BY p.id, p.name ORDER BY p.name'
            );
            $statement->execute(['user_id' => $userId]);

            return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'chats' => (int) $row['chats']], $statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (\PDOException) {
            return [];
        }
    }

    public function find(int $userId, int $projectId): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, name FROM ai_projects WHERE id = :id AND user_id = :user_id');
        $statement->execute(['id' => $projectId, 'user_id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function create(int $userId, string $name): int
    {
        $name = $this->cleanName($name);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ai_projects WHERE user_id = :user_id');
        $count->execute(['user_id' => $userId]);
        if ((int) $count->fetchColumn() >= self::MAX_PROJECTS) {
            throw new InvalidArgumentException('You can have up to ' . self::MAX_PROJECTS . ' projects.');
        }
        $this->assertUnique($userId, $name, null);
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO ai_projects (user_id, name, created_at, updated_at) VALUES (:user_id, :name, :now, :now)')
            ->execute(['user_id' => $userId, 'name' => $name, 'now' => $now]);

        return (int) $this->pdo->lastInsertId();
    }

    public function rename(int $userId, int $projectId, string $name): void
    {
        $name = $this->cleanName($name);
        if ($this->find($userId, $projectId) === null) {
            throw new InvalidArgumentException('That project is not available.');
        }
        $this->assertUnique($userId, $name, $projectId);
        $this->pdo->prepare('UPDATE ai_projects SET name = :name, updated_at = :now WHERE id = :id AND user_id = :user_id')
            ->execute(['name' => $name, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $projectId, 'user_id' => $userId]);
    }

    /** Deletes the project; its chats are kept and simply leave the project. */
    public function delete(int $userId, int $projectId): void
    {
        if ($this->find($userId, $projectId) === null) {
            throw new InvalidArgumentException('That project is not available.');
        }
        $this->pdo->prepare('UPDATE ai_conversations SET project_id = NULL WHERE project_id = :id AND user_id = :user_id')
            ->execute(['id' => $projectId, 'user_id' => $userId]);
        $this->pdo->prepare('DELETE FROM ai_projects WHERE id = :id AND user_id = :user_id')
            ->execute(['id' => $projectId, 'user_id' => $userId]);
    }

    /** Puts a chat in a project (or none with $projectId = null). */
    public function moveChat(int $userId, int $conversationId, ?int $projectId): void
    {
        if ($projectId !== null && $this->find($userId, $projectId) === null) {
            throw new InvalidArgumentException('That project is not available.');
        }
        $this->pdo->prepare('UPDATE ai_conversations SET project_id = :project_id WHERE id = :id AND user_id = :user_id')
            ->execute(['project_id' => $projectId, 'id' => $conversationId, 'user_id' => $userId]);
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('Project names can be 1 to 60 characters.');
        }

        return $name;
    }

    private function assertUnique(int $userId, string $name, ?int $exceptId): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM ai_projects WHERE user_id = :user_id AND LOWER(name) = LOWER(:name)');
        $statement->execute(['user_id' => $userId, 'name' => $name]);
        $existing = $statement->fetchColumn();
        if ($existing !== false && (int) $existing !== $exceptId) {
            throw new InvalidArgumentException('You already have a project called ' . $name . '.');
        }
    }
}
