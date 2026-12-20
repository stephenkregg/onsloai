<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ContactService;
use App\Support\Csrf;
use InvalidArgumentException;

/** Contacts: each member's private address book. */
final class ContactsController
{
    public function index(): void
    {
        $user = $this->requireUser();
        $search = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
        $favorites = ($_GET['view'] ?? '') === 'favorites';
        try {
            $contacts = (new ContactService(app_db()))->list((int) $user['id'], $search, $favorites);
            $ready = true;
        } catch (\PDOException) {
            $contacts = [];
            $ready = false;
        }
        render('contacts/index', [
            'title' => 'Contacts',
            'user' => $user,
            'ready' => $ready,
            'contacts' => $contacts,
            'search' => $search,
            'favorites' => $favorites,
            'editId' => (int) ($_GET['edit'] ?? 0),
            'flashMessage' => take_flash_message(),
        ]);
    }

    public function save(): void
    {
        $this->act(static function (ContactService $contacts, int $userId): string {
            $id = (int) ($_POST['contact_id'] ?? 0);
            $saved = $contacts->save($userId, $_POST, $id > 0 ? $id : null);
            set_flash_message('success', $id > 0 ? 'Contact updated.' : 'Contact added.');

            return '/contacts#contact-' . $saved;
        });
    }

    public function favorite(): void
    {
        $this->act(static function (ContactService $contacts, int $userId): string {
            $contacts->setFavorite($userId, (int) ($_POST['contact_id'] ?? 0), ($_POST['favorite'] ?? '') === '1');

            return '/contacts' . (($_POST['view'] ?? '') === 'favorites' ? '?view=favorites' : '') . '#contact-' . (int) ($_POST['contact_id'] ?? 0);
        });
    }

    public function delete(): void
    {
        $this->act(static function (ContactService $contacts, int $userId): string {
            $contacts->delete($userId, (int) ($_POST['contact_id'] ?? 0));
            set_flash_message('success', 'Contact deleted.');

            return '/contacts';
        });
    }

    public function addTeam(): void
    {
        $this->act(static function (ContactService $contacts, int $userId): string {
            $added = $contacts->addTeam($userId);
            set_flash_message('success', $added === 0 ? 'Your team is already in your contacts.' : 'Added ' . $added . ' team ' . ($added === 1 ? 'member' : 'members') . '.');

            return '/contacts';
        });
    }

    public function import(): void
    {
        $this->act(static function (ContactService $contacts, int $userId): string {
            $file = $_FILES['vcard'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                throw new InvalidArgumentException('Choose a .vcf contacts file to import.');
            }
            if ((int) $file['size'] > 2 * 1048576) {
                throw new InvalidArgumentException('Contact files must be 2 MB or smaller.');
            }
            $added = $contacts->importVcard($userId, (string) file_get_contents((string) $file['tmp_name']));
            set_flash_message($added > 0 ? 'success' : 'error', $added > 0 ? 'Imported ' . $added . ' contacts.' : 'No contacts were found in that file.');

            return '/contacts';
        });
    }

    public function export(): void
    {
        $user = $this->requireUser();
        header('Content-Type: text/vcard; charset=utf-8');
        header('Content-Disposition: attachment; filename="ONSLO contacts.vcf"');
        header('Cache-Control: private, no-store');
        echo (new ContactService(app_db()))->exportVcard((int) $user['id']);
    }

    private function act(callable $action): void
    {
        $user = $this->requireUser();
        $token = $_POST['_token'] ?? null;
        if (!Csrf::isValid(is_string($token) ? $token : null)) {
            http_response_code(419);
            render('error', ['title' => 'Request expired', 'message' => 'Refresh the page and try again.'], 419);
            return;
        }
        try {
            redirect($action(new ContactService(app_db()), (int) $user['id']));
        } catch (InvalidArgumentException|\PDOException $exception) {
            set_flash_message('error', $exception instanceof \PDOException ? 'Contacts are being set up. Press Fix in Admin, then try again.' : $exception->getMessage());
            $id = (int) ($_POST['contact_id'] ?? 0);
            redirect('/contacts' . ($id > 0 ? '?edit=' . $id . '#contact-' . $id : '#new-contact'));
        }
    }

    private function requireUser(): array
    {
        $user = current_user();
        if ($user === null) {
            redirect('/login');
        }

        return $user;
    }
}
