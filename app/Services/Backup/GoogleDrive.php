<?php

namespace App\Services\Backup;

use App\Models\SecureSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The operator's Google Drive, spoken to directly over its REST API (#backups).
 *
 * No Google SDK: it is tens of megabytes to call five endpoints, and this
 * project already writes its own xlsx and barcodes for the same reason.
 *
 * ⚠️ SCOPE IS `drive.file` — this app can see and touch ONLY the files and
 * folders it created itself. It cannot read anything else in the operator's
 * Drive, cannot list it, and cannot delete it. Asking for full Drive access
 * to store backups would hand anyone who ever got this server's token the
 * operator's entire Drive. Pruning is narrower still: it only deletes files
 * this app tagged as backups.
 *
 * Secrets live in `secure_settings`, encrypted with the app key, and are read
 * here only. Client id and secret may also come from .env.
 */
class GoogleDrive
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    protected const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';

    protected const TOKEN = 'https://oauth2.googleapis.com/token';

    protected const REVOKE = 'https://oauth2.googleapis.com/revoke';

    protected const API = 'https://www.googleapis.com/drive/v3';

    protected const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

    protected const FOLDER = 'application/vnd.google-apps.folder';

    /** The tag every backup file carries, so pruning can never touch anything else. */
    public const TAG = 'knSofticPosBackup';

    protected ?string $accessToken = null;

    protected int $accessTokenExpiresAt = 0;

    /** @var array<string, string> folder path => id, for one run */
    protected array $folders = [];

    // ═════════════════════════════════════════════════════════════ state

    public function clientId(): ?string
    {
        return SecureSetting::value('google_drive.client_id') ?: (config('backup.drive.client_id') ?: null);
    }

    protected function clientSecret(): ?string
    {
        return SecureSetting::value('google_drive.client_secret') ?: (config('backup.drive.client_secret') ?: null);
    }

    public function hasCredentials(): bool
    {
        return $this->clientId() !== null && $this->clientSecret() !== null;
    }

    public function isConnected(): bool
    {
        return $this->hasCredentials() && SecureSetting::value('google_drive.refresh_token') !== null;
    }

    public function account(): ?string
    {
        return SecureSetting::value('google_drive.email');
    }

    public function redirectUri(): string
    {
        return route('admin.backups.google.callback');
    }

    // ═════════════════════════════════════════════════════════════ connecting

    public function authorizationUrl(string $state): string
    {
        return self::AUTH.'?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            // offline + consent: the only combination that reliably returns a
            // refresh token, which is what lets a 1 am backup run with nobody
            // signed in.
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /** Trade the one-time code for a refresh token, and remember who connected. */
    public function connect(string $code, ?int $adminId = null): string
    {
        $response = Http::asForm()->timeout(30)->post(self::TOKEN, [
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);

        $this->fail($response, 'Google did not accept the sign-in');

        $refresh = $response->json('refresh_token');

        if (! is_string($refresh) || $refresh === '') {
            throw new RuntimeException(
                'Google signed in but sent no refresh token, so backups could not run unattended. '
                .'Remove this app under myaccount.google.com → Security → Third-party access, then connect again.'
            );
        }

        $this->accessToken = (string) $response->json('access_token');
        $this->accessTokenExpiresAt = time() + (int) $response->json('expires_in', 3600) - 60;

        SecureSetting::put('google_drive.refresh_token', $refresh, $adminId);
        SecureSetting::put('google_drive.root_id', null);

        $email = (string) $this->api()->get(self::API.'/about', ['fields' => 'user(emailAddress)'])->json('user.emailAddress', '');
        SecureSetting::put('google_drive.email', $email !== '' ? $email : null, $adminId);

        return $email;
    }

    public function disconnect(): void
    {
        $refresh = SecureSetting::value('google_drive.refresh_token');

        if ($refresh !== null) {
            // Best effort: a revoke that fails must not leave the token here.
            rescue(fn () => Http::asForm()->timeout(15)->post(self::REVOKE, ['token' => $refresh]), report: false);
        }

        foreach (['refresh_token', 'email', 'root_id'] as $key) {
            SecureSetting::put('google_drive.'.$key, null);
        }

        $this->accessToken = null;
    }

    // ═════════════════════════════════════════════════════════════ folders

    /**
     * The folder at this path under the backup root, made if missing.
     *
     * @param  list<string>  $path  e.g. ['Shops', 'Ali Traders (#7)', '2026-12-24']
     */
    public function folder(array $path): string
    {
        $parent = $this->root();
        $walked = '';

        foreach ($path as $name) {
            $walked .= '/'.$name;
            $parent = $this->folders[$walked] ??= $this->findOrMakeFolder($name, $parent);
        }

        return $parent;
    }

    protected function root(): string
    {
        $stored = SecureSetting::value('google_drive.root_id');

        if ($stored !== null && $this->folderStillThere($stored)) {
            return $stored;
        }

        $id = $this->findOrMakeFolder((string) config('backup.drive.folder'), 'root');
        SecureSetting::put('google_drive.root_id', $id);

        return $id;
    }

    protected function folderStillThere(string $id): bool
    {
        $response = $this->api()->get(self::API.'/files/'.$id, ['fields' => 'id,trashed']);

        return $response->successful() && ! $response->json('trashed');
    }

    protected function findOrMakeFolder(string $name, string $parent): string
    {
        $query = sprintf(
            "name = '%s' and mimeType = '%s' and '%s' in parents and trashed = false",
            str_replace(['\\', "'"], ['\\\\', "\\'"], $name),
            self::FOLDER,
            $parent,
        );

        $found = $this->api()->get(self::API.'/files', ['q' => $query, 'fields' => 'files(id)', 'spaces' => 'drive']);
        $this->fail($found, 'Could not look for a folder on Google Drive');

        if ($id = $found->json('files.0.id')) {
            return (string) $id;
        }

        $made = $this->api()->post(self::API.'/files?fields=id', [
            'name' => $name,
            'mimeType' => self::FOLDER,
            'parents' => [$parent],
        ]);
        $this->fail($made, 'Could not make a folder on Google Drive');

        return (string) $made->json('id');
    }

    // ═════════════════════════════════════════════════════════════ files

    /**
     * Upload a file into a folder. Resumable upload, so a 300 MB archive is
     * no different from a 300 KB one.
     *
     * @return array{id: string, size: int}
     */
    public function upload(string $localPath, string $name, string $folderId, bool $prunable = true): array
    {
        $size = (int) filesize($localPath);

        $start = $this->api()
            ->withHeaders([
                'X-Upload-Content-Type' => 'application/zip',
                'X-Upload-Content-Length' => (string) $size,
            ])
            ->post(self::UPLOAD.'?uploadType=resumable&fields=id,size', [
                'name' => $name,
                'parents' => [$folderId],
                'mimeType' => 'application/zip',
                // Untagged = never pruned. Used for the last copy of a shop
                // that has been deleted: there is no newer one to replace it.
                'appProperties' => $prunable ? [self::TAG => '1'] : ['knSofticPosKeep' => '1'],
            ]);

        $this->fail($start, "Google Drive would not start the upload of {$name}");

        $location = $start->header('Location');

        if ($location === '') {
            throw new RuntimeException("Google Drive gave no upload address for {$name}.");
        }

        $stream = fopen($localPath, 'rb');

        try {
            $done = $this->api()
                ->timeout(900)
                ->withBody($stream, 'application/zip')
                ->put($location);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->fail($done, "Upload of {$name} to Google Drive failed");

        return ['id' => (string) $done->json('id'), 'size' => $size];
    }

    /**
     * Delete backup files older than the cutoff. ONLY files this app tagged —
     * `drive.file` already keeps it out of everything else, and the tag keeps
     * it off anything else it may one day create.
     */
    public function prune(\DateTimeInterface $before): int
    {
        $deleted = 0;
        $page = null;

        do {
            $list = $this->api()->get(self::API.'/files', array_filter([
                'q' => sprintf(
                    "appProperties has { key='%s' and value='1' } and createdTime < '%s' and trashed = false",
                    self::TAG,
                    $before->format('Y-m-d\TH:i:s\Z'),
                ),
                'fields' => 'nextPageToken,files(id)',
                'pageSize' => 100,
                'pageToken' => $page,
            ]));

            $this->fail($list, 'Could not list old backups on Google Drive');

            foreach ((array) $list->json('files', []) as $file) {
                if ($this->api()->delete(self::API.'/files/'.$file['id'])->successful()) {
                    $deleted++;
                }
            }

            $page = $list->json('nextPageToken');
        } while ($page);

        return $deleted;
    }

    // ═════════════════════════════════════════════════════════════ plumbing

    protected function api(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(60);
    }

    protected function accessToken(): string
    {
        if ($this->accessToken !== null && time() < $this->accessTokenExpiresAt) {
            return $this->accessToken;
        }

        $refresh = SecureSetting::value('google_drive.refresh_token');

        if ($refresh === null || ! $this->hasCredentials()) {
            throw new RuntimeException('Google Drive is not connected.');
        }

        $response = Http::asForm()->timeout(30)->post(self::TOKEN, [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);

        if ($response->json('error') === 'invalid_grant') {
            // The operator revoked access, or the token lapsed. Say so plainly:
            // "invalid_grant" means nothing to the person who has to fix it.
            throw new RuntimeException('Google Drive access was withdrawn or has expired. Connect Google Drive again from Admin → Backups.');
        }

        $this->fail($response, 'Could not sign in to Google Drive');

        $this->accessToken = (string) $response->json('access_token');
        $this->accessTokenExpiresAt = time() + (int) $response->json('expires_in', 3600) - 60;

        return $this->accessToken;
    }

    protected function fail(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }

        $detail = $response->json('error.message')
            ?? $response->json('error_description')
            ?? $response->json('error')
            ?? ('HTTP '.$response->status());

        throw new RuntimeException($what.': '.(is_string($detail) ? $detail : json_encode($detail)));
    }
}
