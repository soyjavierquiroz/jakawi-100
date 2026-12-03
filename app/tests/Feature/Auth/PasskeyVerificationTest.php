<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, Notification, Queue};
use Laravel\Passkeys\Actions\VerifyPasskey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Webauthn\Exception\UnsupportedFeatureException;

class PasskeyVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'No pudimos verificar tu llave de acceso. Inténtalo nuevamente';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
    }

    private function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** A bounded virtual authenticator: no external device, identity, email or network. */
    private function registration(User $user): array
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($key)['ec'];
        $id = random_bytes(32);
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)."\x22\x58\x20".str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $auth = hash('sha256', 'jakawi.com', true)."\x45".pack('N', 0).str_repeat("\0", 16).pack('n', strlen($id)).$id.$cose;
        $attestation = "\xa3\x63fmt\x64none\x68authData\x58".chr(strlen($auth)).$auth."\x67attStmt\xa0";
        $client = json_encode(['type' => 'webauthn.create', 'challenge' => $options['challenge'], 'origin' => 'https://jakawi.com', 'crossOrigin' => false]);

        return ['key' => $key, 'id' => $id, 'handle' => $options['user']['id'], 'credential' => [
            'id' => $this->b64($id), 'rawId' => $this->b64($id), 'type' => 'public-key',
            'response' => ['clientDataJSON' => $this->b64($client), 'attestationObject' => $this->b64($attestation), 'transports' => ['internal']],
        ]];
    }

    private function register(User $user): array
    {
        $device = $this->registration($user);
        $this->postJson('/user/passkeys', ['name' => 'Isolated virtual authenticator', 'credential' => $device['credential']])->assertSuccessful();
        $device['passkey'] = $user->passkeys()->sole();

        return $device;
    }

    private function logout(): void
    {
        Auth::logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function assertion(array $device, array $options, int $counter = 1, string $origin = 'https://jakawi.com', int $flags = 5): array
    {
        $auth = hash('sha256', 'jakawi.com', true).chr($flags).pack('N', $counter);
        $client = json_encode(['type' => 'webauthn.get', 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false]);
        openssl_sign($auth.hash('sha256', $client, true), $signature, $device['key'], OPENSSL_ALGO_SHA256);

        return ['id' => $this->b64($device['id']), 'rawId' => $this->b64($device['id']), 'type' => 'public-key',
            'response' => ['authenticatorData' => $this->b64($auth), 'clientDataJSON' => $this->b64($client), 'signature' => $this->b64($signature), 'userHandle' => $device['handle']]];
    }

    public function test_valid_registration_and_signed_login_preserve_credential_ownership(): void
    {
        $owner = User::factory()->create();
        $device = $this->register($owner);
        $passkey = $device['passkey'];
        $this->assertSame($owner->id, $passkey->user_id);
        $this->assertSame($this->b64($device['id']), $passkey->credential_id);
        $this->assertDatabaseCount('passkeys', 1);
        $other = User::factory()->create();
        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])->deleteJson('/user/passkeys/'.$passkey->id)->assertForbidden();
        $this->logout();
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->postJson('/passkeys/login', ['credential' => $this->assertion($device, $options)])->assertSuccessful();
        $this->assertAuthenticatedAs($owner);
        $this->assertSame(1, $passkey->fresh()->credential['counter']);
        $this->assertNotNull($passkey->fresh()->last_used_at);
        $this->assertDatabaseCount('passkeys', 1);
        Notification::assertNothingSent();
    }

    public function test_reused_assertion_with_new_challenge_is_422_without_login_or_credential_changes(): void
    {
        $owner = User::factory()->create();
        $device = $this->register($owner);
        $this->logout();
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $assertion = $this->assertion($device, $options);
        $this->postJson('/passkeys/login', ['credential' => $assertion])->assertSuccessful();
        $this->logout();
        $before = $device['passkey']->fresh()->getAttributes();
        $accounts = User::count();
        $this->getJson('/passkeys/login/options')->assertOk();
        $response = $this->postJson('/passkeys/login', ['credential' => $assertion]);
        $response->assertUnprocessable()->assertExactJson(['message' => self::MESSAGE, 'errors' => ['credential' => [self::MESSAGE]]]);
        $this->assertGuest();
        $this->assertSame($accounts, User::count());
        $this->assertSame($before, $device['passkey']->fresh()->getAttributes());
        $this->assertDatabaseCount('passkeys', 1);
        $this->assertFalse($response->headers->has('Location'));
        $this->get('/mi-jakawi')->assertRedirect('/login');
    }

    public static function invalidAssertions(): array
    {
        return [['challenge'], ['signature'], ['origin'], ['user_handle'], ['user_verification'], ['counter']];
    }

    #[DataProvider('invalidAssertions')]
    public function test_invalid_assertion_is_controlled_and_does_not_authenticate(string $failure): void
    {
        $device = $this->register(User::factory()->create());
        if ($failure === 'counter') {
            $credential = $device['passkey']->credential;
            $credential['counter'] = 1;
            $device['passkey']->update(['credential' => $credential]);
        }
        $this->logout();
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        if ($failure === 'challenge') $options['challenge'] = $this->b64(random_bytes(32));
        $payload = $this->assertion($device, $options, origin: $failure === 'origin' ? 'https://other.qa.invalid' : 'https://jakawi.com', flags: $failure === 'user_verification' ? 1 : 5);
        if ($failure === 'signature') $payload['response']['signature'] = $this->b64("\x30\x06\x02\x01\x01\x02\x01\x01");
        if ($failure === 'user_handle') $payload['response']['userHandle'] = $this->b64(random_bytes(32));
        $before = $device['passkey']->fresh()->getAttributes();
        $this->postJson('/passkeys/login', ['credential' => $payload])->assertUnprocessable()->assertExactJson(['message' => self::MESSAGE, 'errors' => ['credential' => [self::MESSAGE]]]);
        $this->assertGuest();
        $this->assertSame($before, $device['passkey']->fresh()->getAttributes());
    }

    public function test_invalid_registration_does_not_create_a_credential(): void
    {
        $owner = User::factory()->create();
        $device = $this->registration($owner);
        $this->getJson('/user/passkeys/options')->assertOk(); // New challenge invalidates the earlier registration response.
        $this->postJson('/user/passkeys', ['name' => 'Rejected credential', 'credential' => $device['credential']])->assertUnprocessable()
            ->assertExactJson(['message' => self::MESSAGE, 'errors' => ['credential' => [self::MESSAGE]]]);
        $this->assertDatabaseCount('passkeys', 0);
        $this->assertAuthenticatedAs($owner);
    }

    public function test_failed_confirmation_does_not_confirm_password_or_change_the_owner(): void
    {
        $owner = User::factory()->create();
        $device = $this->register($owner);
        $this->flushSession();
        $options = $this->getJson('/passkeys/confirm/options')->assertOk()->json('options');
        $options['challenge'] = $this->b64(random_bytes(32));
        $this->postJson('/passkeys/confirm', ['credential' => $this->assertion($device, $options)])->assertUnprocessable()
            ->assertExactJson(['message' => self::MESSAGE, 'errors' => ['credential' => [self::MESSAGE]]])->assertSessionMissing('auth.password_confirmed_at');
        $this->assertAuthenticatedAs($owner);
        $this->assertSame(0, $device['passkey']->fresh()->credential['counter']);
        $this->assertNull($device['passkey']->fresh()->last_used_at);
    }

    public static function internalFailures(): array
    {
        return [[new \RuntimeException('Internal service failure')], [UnsupportedFeatureException::create('Internal unsupported configuration')]];
    }

    #[DataProvider('internalFailures')]
    public function test_unexpected_internal_errors_remain_internal_errors(\Throwable $error): void
    {
        $device = $this->register(User::factory()->create());
        $this->logout();
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andThrow($error);
        $this->postJson('/passkeys/login', ['credential' => $this->assertion($device, $options)])->assertServerError()->assertJsonMissing(['message' => self::MESSAGE]);
        $this->assertGuest();
        $this->assertNull($device['passkey']->fresh()->last_used_at);
    }
}
