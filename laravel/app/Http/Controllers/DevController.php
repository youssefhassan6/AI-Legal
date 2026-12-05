<?php

namespace App\Http\Controllers;

use App\Services\DevAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Inertia\Inertia;

class DevController extends Controller
{
    /** Env keys editable from the panel, per file. */
    private const ENV_KEYS = [
        'agent' => ['GEMINI_API_KEY', 'GEMINI_MODEL'],
        'laravel' => [
            'APP_URL', 'AGENT_URL',
            'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS',
            'IMAP_HOST', 'IMAP_PORT', 'IMAP_USER', 'IMAP_PASSWORD',
        ],
    ];

    private const SECRET_KEYS = ['GEMINI_API_KEY', 'MAIL_PASSWORD', 'IMAP_PASSWORD'];

    // ---------- auth ----------

    public function showLogin()
    {
        if (session('dev_auth')) {
            return redirect()->route('dev.panel');
        }

        return Inertia::render('Dev/Login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);

        $email = config('services.dev.email');
        $hash = config('services.dev.password_hash');

        if (! $email || ! $hash
            || ! hash_equals(strtolower($email), strtolower($data['email']))
            || ! Hash::check($data['password'], $hash)) {
            DevAudit::record(DevAudit::LOGIN_FAILURE, $request);

            abort(422, 'Invalid credentials.');
        }

        // Dev and admin are mutually exclusive roles — entering the dev panel
        // drops any admin (web guard) identity held in this session.
        Auth::guard('web')->logout();
        $request->session()->regenerate();
        $request->session()->put('dev_auth', true);

        // Bind the session to where it was established so a stolen cookie is not
        // enough on its own. See App\Http\Middleware\DevAuth.
        $request->session()->put('dev_auth_ip', (string) $request->ip());
        $request->session()->put('dev_auth_ua', \App\Http\Middleware\DevAuth::fingerprint($request));
        $request->session()->put('dev_auth_seen', now()->timestamp);

        DevAudit::record(DevAudit::LOGIN_SUCCESS, $request);

        return response()->json(['ok' => true]);
    }

    public function logout(Request $request)
    {
        DevAudit::record(DevAudit::LOGOUT, $request);

        $request->session()->forget([
            'dev_auth', 'dev_auth_ip', 'dev_auth_ua', 'dev_auth_seen',
        ]);
        $request->session()->regenerate();

        return redirect()->route('dev.login');
    }

    public function panel()
    {
        return Inertia::render('Dev/Panel');
    }

    // ---------- status ----------

    public function overview()
    {
        $root = dirname(base_path());

        $agentService = trim(Process::run(['systemctl', 'is-active', 'legal-agent'])->output()) ?: 'unknown';

        try {
            $agentHttp = Http::timeout(2)->get(config('services.agent.url').'/docs')->status();
        } catch (\Throwable) {
            $agentHttp = null;
        }

        $commit = trim(Process::run(['git', '-C', $root, 'log', '-1', '--format=%h · %s · %cr'])->output());

        return response()->json([
            'agent_service' => $agentService,
            'agent_http' => $agentHttp,
            'commit' => $commit ?: 'unavailable',
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'disk_free_gb' => round(disk_free_space('/') / 1073741824, 2),
            'disk_total_gb' => round(disk_total_space('/') / 1073741824, 2),
            'pending_deploy' => file_exists(storage_path('app/force-deploy')),
            'server_time' => now()->toDateTimeString(),
        ]);
    }

    // ---------- actions ----------

    public function deployNow(Request $request)
    {
        DevAudit::record(DevAudit::DEPLOY_QUEUED, $request);

        file_put_contents(storage_path('app/force-deploy'), now()->toIso8601String());

        return response()->json(['ok' => true, 'message' => 'Deploy queued — starts within 60 seconds. Watch the deploy log.']);
    }

    public function clearCache(Request $request)
    {
        DevAudit::record(DevAudit::CACHE_CLEAR, $request);

        Artisan::call('config:clear');
        Artisan::call('route:clear');
        Artisan::call('view:clear');
        Artisan::call('cache:clear');
        Artisan::call('config:cache');
        Artisan::call('route:cache');
        Artisan::call('view:cache');

        return response()->json(['ok' => true, 'message' => 'All caches rebuilt.']);
    }

    public function restartAgent(Request $request)
    {
        DevAudit::record(DevAudit::AGENT_RESTART, $request);

        $result = Process::run(['sudo', '-n', 'systemctl', 'restart', 'legal-agent']);

        if (! $result->successful()) {
            abort(500, 'Restart failed: '.trim($result->errorOutput()));
        }

        return response()->json(['ok' => true, 'message' => 'Agent restarted.']);
    }

    // ---------- env editing ----------

    public function envShow()
    {
        $out = [];
        foreach (self::ENV_KEYS as $file => $keys) {
            $values = $this->parseEnv($this->envPath($file));
            foreach ($keys as $key) {
                $raw = $values[$key] ?? '';
                $out[] = [
                    'file' => $file,
                    'key' => $key,
                    'secret' => in_array($key, self::SECRET_KEYS),
                    'value' => in_array($key, self::SECRET_KEYS) ? $this->mask($raw) : $raw,
                    'set' => $raw !== '',
                ];
            }
        }

        return response()->json($out);
    }

    public function envUpdate(Request $request)
    {
        $data = $request->validate([
            'file' => 'required|in:agent,laravel',
            'key' => 'required|string',
            'value' => 'present|string|max:2000',
        ]);

        if (! in_array($data['key'], self::ENV_KEYS[$data['file']])) {
            abort(422, 'This key is not editable.');
        }

        // keep the file valid: env values must stay on one line
        $value = str_replace(["\r", "\n"], '', $data['value']);
        if ($value !== '' && preg_match('/[\s#"\']/', $value)) {
            $value = '"'.str_replace('"', '\"', $value).'"';
        }

        $path = $this->envPath($data['file']);
        if (! is_writable($path)) {
            abort(500, "File {$path} is not writable by the server.");
        }

        $content = file_get_contents($path);
        $line = $data['key'].'='.$value;
        $pattern = '/^'.preg_quote($data['key'], '/').'=.*$/m';
        $content = preg_match($pattern, $content)
            ? preg_replace($pattern, $line, $content)
            : rtrim($content)."\n".$line."\n";
        file_put_contents($path, $content);

        // Key name only — never the value. envShow() masks secrets on read and
        // the audit trail must not undo that on write.
        DevAudit::record(DevAudit::ENV_UPDATE, $request, $data['file'].'/'.$data['key']);

        $message = $data['key'].' saved.';
        if ($data['file'] === 'laravel') {
            Artisan::call('config:cache');
            $message .= ' Config cache rebuilt.';
        } else {
            $restart = Process::run(['sudo', '-n', 'systemctl', 'restart', 'legal-agent']);
            $message .= $restart->successful()
                ? ' Agent restarted.'
                : ' (agent auto-restart failed)';
        }

        return response()->json(['ok' => true, 'message' => $message]);
    }

    // ---------- logs ----------

    public function logs(Request $request)
    {
        $which = $request->query('which', 'deploy');

        $text = match ($which) {
            'deploy' => $this->tailFile('/var/www/deploy.log'),
            'laravel' => $this->tailFile(storage_path('logs/laravel.log')),
            'agent' => $this->agentLog(),
            default => abort(422, 'Unknown log.'),
        };

        return response()->json(['which' => $which, 'text' => $text]);
    }

    // ---------- helpers ----------

    private function envPath(string $file): string
    {
        return $file === 'agent' ? dirname(base_path()).'/.env' : base_path('.env');
    }

    private function parseEnv(string $path): array
    {
        if (! is_readable($path)) {
            return [];
        }
        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m)) {
                $values[$m[1]] = trim($m[2], '"\'');
            }
        }

        return $values;
    }

    private function mask(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return strlen($value) > 8 ? '••••••••'.substr($value, -4) : '••••••••';
    }

    private function tailFile(string $path, int $lines = 150): string
    {
        if (! is_readable($path)) {
            return "(no such file: {$path})";
        }
        $all = file($path, FILE_IGNORE_NEW_LINES);

        return implode("\n", array_slice($all, -$lines));
    }

    private function agentLog(): string
    {
        $result = Process::run(['sudo', '-n', 'journalctl', '-u', 'legal-agent', '-n', '120', '--no-pager']);

        return $result->successful() ? $result->output() : "(could not read service journal)\n".$result->errorOutput();
    }
}
