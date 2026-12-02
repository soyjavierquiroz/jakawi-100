<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SpanishLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_authentication_documents_declare_spanish(): void
    {
        $this->assertSame('es', config('app.locale'));
        foreach (['/login', '/register', '/forgot-password', '/reset-password/example?email=test%40example.test'] as $path) {
            $this->get($path)->assertOk()->assertSee('lang="es"', false);
        }
    }

    public function test_invalid_login_and_recovery_explain_how_to_continue_in_spanish(): void
    {
        $this->post('/login', ['email' => 'no-account@example.test', 'password' => 'incorrect'])
            ->assertSessionHasErrors(['email' => 'El correo electrónico o la contraseña no son correctos.']);
        $this->post('/forgot-password', ['email' => 'invalid'])
            ->assertSessionHasErrors(['email' => 'Ingresa un correo electrónico válido.']);
    }

    public function test_recovery_status_is_spanish_without_sending_email(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post('/forgot-password', ['email' => $user->email])
            ->assertSessionHas('status', '¡Listo! Te enviamos un enlace para recuperar tu contraseña.');
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_invalid_reset_link_keeps_security_and_returns_a_spanish_error(): void
    {
        $user = User::factory()->create();
        $before = $user->password;
        $this->post('/reset-password', ['email' => $user->email, 'token' => 'invalid-token', 'password' => 'different-password', 'password_confirmation' => 'different-password'])
            ->assertSessionHasErrors(['email' => 'Este enlace ya no es válido. Solicita uno nuevo para recuperar tu acceso.']);
        $this->assertSame($before, $user->fresh()->password);
    }

    public function test_required_and_password_confirmation_follow_the_glossary(): void
    {
        $errors = Validator::make(['password' => 'abcdef', 'password_confirmation' => 'different'], ['name' => 'required', 'password' => 'confirmed'])->errors();
        $this->assertSame('Este campo es obligatorio.', $errors->first('name'));
        $this->assertSame('Las contraseñas no coinciden.', $errors->first('password'));
    }
}
