<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupRun;
use App\Models\SecureSetting;
use App\Services\AuditService;
use App\Services\Backup\GoogleDrive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Admin → Backups: connect Google Drive, send a copy now, and see what
 * actually arrived (#backups).
 *
 * The client secret is write-only on this screen. It is stored encrypted and
 * never rendered back — not even masked from its real value — because a page
 * that can show a secret is a page that can leak one.
 */
class BackupController extends Controller
{
    public function __construct(
        protected GoogleDrive $drive,
        protected AuditService $audit,
    ) {}

    public function index(): View
    {
        $heartbeat = Cache::get('pos.scheduler.heartbeat');

        return view('admin.backups.index', [
            'connected' => $this->drive->isConnected(),
            'hasCredentials' => $this->drive->hasCredentials(),
            'clientId' => $this->drive->clientId(),
            'account' => $this->drive->account(),
            'redirectUri' => $this->drive->redirectUri(),
            'runs' => BackupRun::query()->with('admin:id,name')->latest('started_at')->paginate(15),
            'cronAlive' => $heartbeat !== null && now()->diffInMinutes($heartbeat, absolute: true) < 30,
            'folder' => (string) config('backup.drive.folder'),
            'retention' => (int) config('backup.drive.retention_days'),
            'tz' => (string) config('backup.timezone'),
            'php' => $this->cliPhp(),
            'webUser' => $this->webUser(),
        ]);
    }

    /** The CLI binary for the cron line — under PHP-FPM, PHP_BINARY is the FPM daemon. */
    protected function cliPhp(): string
    {
        $binary = (string) PHP_BINARY;

        if ($binary === '' || ! str_contains(basename($binary), 'php') || str_contains($binary, 'httpd')) {
            return 'php';
        }

        return str_replace(['sbin/php-fpm', 'php-fpm'], ['bin/php', 'php'], $binary);
    }

    /** Who the site runs as, so the cron line writes files the site can still write to. */
    protected function webUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $name = posix_getpwuid(posix_geteuid())['name'] ?? null;

            if (is_string($name) && $name !== '' && $name !== 'root') {
                return $name;
            }
        }

        return 'www';
    }

    public function saveCredentials(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/\.apps\.googleusercontent\.com$/'],
            'client_secret' => [$this->drive->hasCredentials() ? 'nullable' : 'required', 'string', 'max:255'],
        ], [
            'client_id.regex' => 'That is not a Google OAuth client id — it ends in .apps.googleusercontent.com.',
        ]);

        $adminId = (int) auth('admin')->id();
        $changedClient = $data['client_id'] !== $this->drive->clientId();

        SecureSetting::put('google_drive.client_id', trim($data['client_id']), $adminId);

        if (filled($data['client_secret'] ?? null)) {
            SecureSetting::put('google_drive.client_secret', trim($data['client_secret']), $adminId);
        }

        // A token belongs to the client that issued it.
        if ($changedClient && $this->drive->isConnected()) {
            $this->drive->disconnect();
        }

        $this->audit->log('backup.drive_credentials_saved', null, 'Google Drive client credentials saved.');

        return back()->with('success', 'Saved. Now press "Connect Google Drive".');
    }

    public function connect(Request $request): RedirectResponse
    {
        if (! $this->drive->hasCredentials()) {
            return back()->with('error', 'Save the Google client id and secret first.');
        }

        $state = Str::random(40);
        $request->session()->put('google_drive.oauth_state', $state);

        return redirect()->away($this->drive->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $expected = $request->session()->pull('google_drive.oauth_state');

        // The state ties this answer to a button THIS admin pressed. Without it,
        // anyone could send an admin a link that connects THEIR Drive and
        // collect every shop's data from then on.
        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->route('admin.backups.index')
                ->with('error', 'That Google answer did not come from a "Connect" press on this screen. Try again.');
        }

        if ($request->filled('error')) {
            return redirect()->route('admin.backups.index')
                ->with('error', 'Google Drive was not connected: '.Str::limit((string) $request->query('error'), 100));
        }

        try {
            $email = $this->drive->connect((string) $request->query('code'), (int) auth('admin')->id());
        } catch (Throwable $e) {
            return redirect()->route('admin.backups.index')->with('error', $e->getMessage());
        }

        $this->audit->log('backup.drive_connected', null, 'Google Drive connected'.($email ? " ({$email})" : '').'.');

        return redirect()->route('admin.backups.index')
            ->with('success', 'Google Drive connected'.($email ? " as {$email}" : '').'. Press "Backup now" to send the first copy.');
    }

    public function disconnect(): RedirectResponse
    {
        $this->drive->disconnect();
        $this->audit->log('backup.drive_disconnected', null, 'Google Drive disconnected.');

        return back()->with('success', 'Google Drive disconnected. Backups already on Drive stay there.');
    }

    public function run(): RedirectResponse
    {
        if (! $this->drive->isConnected()) {
            return back()->with('error', 'Connect Google Drive first.');
        }

        @set_time_limit(0);
        ignore_user_abort(true);

        $lock = Cache::lock('pos:backup:manual', 3600);

        if (! $lock->get()) {
            return back()->with('error', 'A backup is already running. Give it a few minutes.');
        }

        try {
            Artisan::call('pos:backup', ['--trigger' => 'manual', '--by' => auth('admin')->id()]);
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }

        $run = BackupRun::query()->latest('id')->first();

        if ($run === null || $run->created_at->lt(now()->subMinutes(65))) {
            return back()->with('error', 'The backup did not start. Run `php artisan pos:backup` on the server to see why.');
        }

        $summary = "{$run->shops_uploaded} of {$run->shops_total} shop(s)".($run->full_file ? ' and the whole system' : '');

        return back()->with(
            $run->status === BackupRun::STATUS_OK ? 'success' : 'error',
            match ($run->status) {
                BackupRun::STATUS_OK => "Sent to Google Drive: {$summary}.",
                BackupRun::STATUS_PARTIAL => "Partly sent: {$summary}. See what failed below.",
                default => 'Nothing reached Google Drive: '.($run->message ?? 'see below.'),
            },
        );
    }
}
