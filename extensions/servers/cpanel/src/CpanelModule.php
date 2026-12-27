<?php

namespace Nuvabill\Extensions\Cpanel;

use App\Extensions\Servers\Module;
use App\Extensions\Servers\ModuleResult;
use App\Models\Server;
use App\Models\Service;
use App\Support\Locales;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * cPanel & WHM through WHM API 1, signed in with a WHM API token.
 */
class CpanelModule extends Module
{
    /**
     * WHM privileges this module needs, with the names WHM shows for them.
     */
    private const PRIVILEGES = [
        'create-acct' => 'Create Accounts',
        'suspend-acct' => 'Suspend/Unsuspend Accounts',
        'kill-acct' => 'Terminate Accounts',
        'upgrade-account' => 'Upgrade/Downgrade Accounts',
        'create-user-session' => 'Create User Session',
    ];

    /**
     * Not used by this module, but by add-ons that run cPanel's own tools through WHM.
     */
    private const ADDON_PRIVILEGE = ['cpanel-api' => 'Perform cPanel API and UAPI functions through the WHM API'];

    public function productFields(): array
    {
        return [
            'package' => [
                'label' => 'WHM package',
                'type' => 'text',
                'required' => true,
                'help' => 'The exact package name in WHM → Packages, for example "starter".',
            ],
        ];
    }

    public function serverHelp(): string
    {
        return 'Username is usually "root" (or a reseller). Create an API token in WHM → Development → Manage API Tokens and paste it in "API token".';
    }

    public function defaultPort(): int
    {
        return 2087;
    }

    public function testConnection(Server $server): ModuleResult
    {
        $response = $this->call($server, 'version');

        if (! $response['ok']) {
            return ModuleResult::fail($response['reason']);
        }

        $connected = __('Connected to WHM :version.', ['version' => $response['data']['version'] ?? '']);
        [$warning, $note] = $this->checkPrivileges($server);

        return ModuleResult::ok(implode(' ', array_filter([$connected, $warning, $note])), $warning === null ? [] : ['warning' => true]);
    }

    /**
     * What the API token may not do: a warning when this module needs it (or it could not be checked),
     * and a note when only add-ons do. The connection itself works either way.
     *
     * @return array{string|null, string|null}
     */
    private function checkPrivileges(Server $server): array
    {
        $response = $this->call($server, 'myprivs');
        // WHM gives a list with one object: [{"create-acct": 1, "all": 0, ...}].
        $privileges = $response['data']['privileges'] ?? null;
        $privileges = is_array($privileges) && array_is_list($privileges) ? ($privileges[0] ?? null) : $privileges;

        if (! $response['ok'] || ! is_array($privileges) || $privileges === []) {
            return [__('Nuvabill could not check the permissions of the API token (:error). Clients can only open cPanel when it has ":permission".', [
                'error' => $response['ok'] ? __('no list of permissions in the answer') : rtrim($response['reason'], '.'),
                'permission' => self::PRIVILEGES['create-user-session'],
            ]), null];
        }

        if ((int) ($privileges['all'] ?? 0) === 1) {
            return [null, null];
        }

        $missing = fn (array $wanted): string => implode(', ', array_filter($wanted, fn (string $privilege): bool => (int) ($privileges[$privilege] ?? 0) !== 1, ARRAY_FILTER_USE_KEY));
        $needed = $missing(self::PRIVILEGES);
        $forAddons = $missing(self::ADDON_PRIVILEGE);

        return [
            $needed === '' ? null : __('The API token is missing permissions: :permissions. Add them in WHM → Development → Manage API Tokens.', ['permissions' => $needed]),
            $forAddons === '' ? null : __('The API token does not have ":permission". Only add-ons that show cPanel tools in the client area need it.', ['permission' => $forAddons]),
        ];
    }

    public function create(Service $service): ModuleResult
    {
        if (blank($service->domain)) {
            return ModuleResult::fail(__('A cPanel account needs a domain name.'));
        }

        $username = $service->username ?: $this->makeUsername((string) $service->domain);
        $password = $service->password ?: $this->makePassword();

        $response = $this->call($service->server, 'createacct', [
            'username' => $username,
            'domain' => $service->domain,
            'plan' => (string) $this->productSetting($service, 'package', ''),
            'contactemail' => $service->client->email,
            'password' => $password,
        ], timeout: 120);

        return $response['ok']
            ? ModuleResult::ok(__('Account :username created.', ['username' => $username]), ['username' => $username, 'password' => $password])
            : ModuleResult::fail($response['reason']);
    }

    public function suspend(Service $service, string $reason): ModuleResult
    {
        return $this->result($this->call($service->server, 'suspendacct', ['user' => $service->username, 'reason' => $reason]));
    }

    public function unsuspend(Service $service): ModuleResult
    {
        return $this->result($this->call($service->server, 'unsuspendacct', ['user' => $service->username]));
    }

    public function terminate(Service $service): ModuleResult
    {
        return $this->result($this->call($service->server, 'removeacct', ['username' => $service->username]));
    }

    public function changePackage(Service $service): ModuleResult
    {
        return $this->result($this->call($service->server, 'changepackage', [
            'user' => $service->username,
            'pkg' => (string) $this->productSetting($service, 'package', ''),
        ]));
    }

    public function loginUrl(Service $service): ?string
    {
        if (blank($service->username)) {
            return $this->loginFailed($service, 'the service has no username.');
        }

        $response = Locales::inEnglish(fn (): array => $this->call($service->server, 'create_user_session', ['user' => $service->username, 'service' => 'cpaneld']));

        if (! $response['ok']) {
            return $this->loginFailed($service, $response['reason']);
        }

        $url = $response['data']['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : $this->loginFailed($service, 'WHM did not return a sign-in link.');
    }

    /**
     * cPanel usernames: lowercase letters and digits, start with a letter, at most 16 characters, never "test...".
     */
    public function makeUsername(string $domain): string
    {
        $base = preg_replace('/[^a-z0-9]/', '', Str::lower(Str::before($domain, '.')));
        $base = ltrim((string) $base, '0123456789');

        if ($base === '' || str_starts_with($base, 'test')) {
            $base = 'u'.$base;
        }

        return substr($base, 0, 8).Str::lower(Str::random(3));
    }

    private function makePassword(): string
    {
        return Str::password(16, symbols: false).'!9a';
    }

    /**
     * @param  array{ok: bool, reason: string, data: array<string, mixed>}  $response
     */
    private function result(array $response): ModuleResult
    {
        return $response['ok'] ? ModuleResult::ok($response['reason']) : ModuleResult::fail($response['reason']);
    }

    /**
     * Calls a WHM API 1 function. Values go in a POST body, never in the URL, because WHM and any
     * proxy in front of it log URLs, and createacct sends the account password.
     *
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, reason: string, data: array<string, mixed>}
     */
    private function call(?Server $server, string $function, array $params = [], int $timeout = 30): array
    {
        if ($server === null) {
            return ['ok' => false, 'reason' => __('No server is assigned.'), 'data' => []];
        }

        try {
            $scheme = $server->apiScheme();
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'reason' => $exception->getMessage(), 'data' => []];
        }

        $port = $server->port ?: $this->defaultPort();
        $url = "{$scheme}://{$server->hostname}:{$port}/json-api/{$function}";

        try {
            $response = Http::withHeaders(['Authorization' => 'whm '.($server->username ?: 'root').':'.$server->api_token])
                ->timeout($timeout)
                ->acceptJson()
                ->asForm()
                ->post($url, ['api.version' => 1] + $params);
        } catch (ConnectionException $exception) {
            return ['ok' => false, 'reason' => __('Could not connect to :host: :error', ['host' => $server->hostname, 'error' => $exception->getMessage()]), 'data' => []];
        }

        if ($response->status() === 401 || $response->status() === 403) {
            // A token without the needed privilege may get a 403 that says which one.
            $reason = $response->json('metadata.reason');

            return ['ok' => false, 'reason' => is_string($reason) && $reason !== '' ? $reason : __('WHM rejected the username or API token.'), 'data' => []];
        }

        $ok = (int) $response->json('metadata.result', 0) === 1;

        return [
            'ok' => $ok,
            'reason' => (string) $response->json('metadata.reason', $ok ? 'OK' : __('WHM returned HTTP :status.', ['status' => $response->status()])),
            'data' => (array) $response->json('data', []),
        ];
    }
}
