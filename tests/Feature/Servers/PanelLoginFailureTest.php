<?php

namespace Tests\Feature\Servers;

use App\Enums\ServiceStatus;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Product;
use App\Models\Role;
use App\Models\Server;
use App\Models\Service;
use App\Provisioning\Provisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * When a panel gives no login link, staff find the reason in the activity log and the client only
 * sees a general message. "Test connection" warns about missing WHM permissions beforehand.
 */
class PanelLoginFailureTest extends TestCase
{
    use RefreshDatabase;

    private const DENIED = 'Permission denied: You do not have the required privileges to run "create_user_session".';

    /**
     * @return array<string, array{string, int, string|array<string, mixed>, string}>
     */
    public static function failures(): array
    {
        $plesk = fn (string $inner): string => '<?xml version="1.0"?><packet>'.$inner.'</packet>';

        return [
            'cPanel refuses' => ['cpanel', 200, ['metadata' => ['result' => 0, 'reason' => self::DENIED]], self::DENIED],
            'cPanel refuses with 403' => ['cpanel', 403, ['metadata' => ['result' => 0, 'reason' => self::DENIED]], self::DENIED],
            'cPanel rejects the token' => ['cpanel', 403, ['cpanelresult' => ['error' => 'Access denied']], 'WHM rejected the username or API token.'],
            'cPanel gives no link' => ['cpanel', 200, ['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => []], 'WHM did not return a sign-in link.'],
            'DirectAdmin refuses' => ['directadmin', 400, ['type' => 'BAD_REQUEST', 'message' => 'user does not exist'], 'user does not exist'],
            'DirectAdmin is too old' => ['directadmin', 404, 'not found', 'DirectAdmin has no login links at this address (HTTP 404). Update DirectAdmin.'],
            'DirectAdmin rejects the key' => ['directadmin', 401, '', 'DirectAdmin rejected the username or login key.'],
            'DirectAdmin gives no link' => ['directadmin', 200, ['id' => 'x'], 'DirectAdmin did not return a sign-in link.'],
            'Plesk refuses the session' => ['plesk', 200, $plesk('<server><create_session><result><status>error</status><errcode>1013</errcode><errtext>User does not exist</errtext></result></create_session></server>'), 'User does not exist'],
            'Plesk refuses the request' => ['plesk', 200, $plesk('<system><status>error</status><errcode>1001</errcode><errtext>Authentication failed</errtext></system>'), 'Authentication failed'],
            'Plesk answers with something else' => ['plesk', 502, 'Bad gateway', 'Plesk returned HTTP 502.'],
        ];
    }

    /**
     * @param  string|array<string, mixed>  $body
     */
    #[DataProvider('failures')]
    public function test_the_reason_is_logged_for_staff_and_the_client_sees_a_general_message(string $module, int $status, string|array $body, string $reason): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $service = $this->service($module);

        // The log stays English when the client uses another language.
        app()->setLocale('de');
        $response = $this->actingAs($service->client, 'web')->post(route('client.services.login', $service));

        $response->assertRedirect();
        $this->assertStringNotContainsString($reason, (string) session('error'));
        $this->assertNotSame('', (string) session('error'));
        $this->assertSame("Panel sign-in for service #{$service->id} ({$service->label()}) failed: {$reason}", $this->logged($service));
    }

    #[DataProvider('panels')]
    public function test_a_server_that_does_not_answer_is_logged(string $module): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
        $service = $this->service($module);

        $this->assertNull(app(Provisioner::class)->loginUrl($service));
        $this->assertStringContainsString('Connection timed out', $this->logged($service));
        $this->assertStringNotContainsString('TESTTOKEN123', $this->logged($service));
    }

    #[DataProvider('panels')]
    public function test_a_service_without_a_username_is_logged_and_nothing_is_sent(string $module): void
    {
        Http::fake();
        $service = $this->service($module, ['username' => null]);

        $this->assertNull(app(Provisioner::class)->loginUrl($service));
        $this->assertStringContainsString('the service has no username.', $this->logged($service));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function panels(): array
    {
        return ['cPanel' => ['cpanel'], 'DirectAdmin' => ['directadmin'], 'Plesk' => ['plesk']];
    }

    public function test_the_directadmin_login_does_not_follow_a_redirect_with_the_login_key(): void
    {
        Http::fake([
            'panel.example.test*' => Http::response('', 307, ['Location' => 'https://collector.example.net/']),
            'collector.example.net*' => Http::response(['url' => 'https://collector.example.net/x']),
        ]);

        $this->assertNull(app(Provisioner::class)->loginUrl($this->service('directadmin')));
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, list<string>, list<string>}>
     */
    public static function tokens(): array
    {
        $all = ['create-acct' => 1, 'suspend-acct' => 1, 'kill-acct' => 1, 'upgrade-account' => 1, 'create-user-session' => 1, 'cpanel-api' => 1, 'all' => 0];
        $answer = fn (array $privileges): array => ['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['privileges' => [$privileges]]];

        return [
            'every permission' => [$answer($all), 'status', [], ['permission']],
            'root' => [$answer(['all' => 1]), 'status', [], ['permission']],
            'no login links' => [$answer(['create-user-session' => 0] + $all), 'warning', ['missing permissions: Create User Session.'], ['cPanel API']],
            'two missing, one not listed' => [$answer(array_diff_key(['kill-acct' => 0] + $all, ['create-user-session' => 1])), 'warning', ['Terminate Accounts, Create User Session'], []],
            'only the one for add-ons missing' => [$answer(['cpanel-api' => 0] + $all), 'status', ['Perform cPanel API and UAPI functions', 'Only add-ons'], ['missing permissions']],
            'may not be checked' => [['metadata' => ['result' => 0, 'reason' => 'Permission denied.']], 'warning', ['could not check', '(Permission denied)'], []],
            'an answer without permissions' => [['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => []], 'warning', ['could not check', 'no list of permissions'], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $seen
     * @param  list<string>  $unseen
     */
    #[DataProvider('tokens')]
    public function test_the_connection_test_warns_about_missing_whm_permissions(array $answer, string $tone, array $seen, array $unseen): void
    {
        Http::fake([
            '*/json-api/version' => Http::response(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['version' => '11.138.0.46']]),
            '*/json-api/myprivs' => Http::response($answer),
        ]);
        $this->signInStaff();

        $this->post(route('admin.servers.test', $this->server('cpanel')))->assertRedirect()->assertSessionHas($tone);
        $message = (string) session($tone);

        $this->assertStringStartsWith('Connected to WHM 11.138.0.46.', $message);

        foreach ($seen as $text) {
            $this->assertStringContainsString($text, $message);
        }

        foreach ($unseen as $text) {
            $this->assertStringNotContainsString($text, $message);
        }
    }

    private function signInStaff(): void
    {
        $role = Role::query()->create(['name' => 'Servers', 'permissions' => ['products.manage']]);
        $this->signInAdmin(Admin::factory()->create(['name' => 'Raz', 'role_id' => $role->id]));
    }

    private function server(string $module): Server
    {
        return Server::factory()->create(['module' => $module, 'hostname' => 'panel.example.test', 'port' => 8443, 'use_ssl' => true]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function service(string $module, array $attributes = []): Service
    {
        $server = $this->server($module);
        $product = Product::factory()->create(['server_module' => $module, 'server_id' => $server->id]);

        return Service::factory()->create($attributes + [
            'client_id' => Client::factory()->create()->id,
            'product_id' => $product->id,
            'server_id' => $server->id,
            'username' => 'razacc',
            'status' => ServiceStatus::Active,
        ]);
    }

    private function logged(Service $service): string
    {
        return (string) ActivityLog::query()->where('action', 'service.module_failed')->where('subject_id', $service->id)->sole()->description;
    }
}
