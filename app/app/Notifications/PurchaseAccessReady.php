<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class PurchaseAccessReady extends Notification
{
    public function __construct(public string $url, public string $product, public bool $prepared) {}
    public function via(object $notifiable): array { return ['mail']; }
    public function toMail(object $notifiable): MailMessage
    {
        $pioneer = $this->product === 'Membresía JAKAWI PIONERO';
        return (new MailMessage)->subject($pioneer ? '¡Bienvenido a JAKAWI PIONERO!' : '¡Pago confirmado!')
            ->greeting($pioneer ? '¡Bienvenido a JAKAWI PIONERO!' : '¡Pago confirmado!')
            ->line('Hola, '.($notifiable->name ?? 'qué gusto tenerte aquí').'.')
            ->line('Confirmamos tu pago de '.$this->product.'. Tu compra está asociada a tu cuenta gratuita JAKAWI.')
            ->line($this->prepared ? 'Preparamos tu cuenta. Elige tu contraseña para acceder; no necesitas repetir tus datos ni tu compra.' : 'Usa tu cuenta JAKAWI de siempre para continuar.')
            ->action($pioneer ? 'ELEGIR MI REGALO DIGITAL' : 'DISFRUTAR MI COMPRA', $this->url)
            ->line('Si el enlace vence, recupera tu acceso con este mismo correo. Tu compra se conserva.');
    }
}
