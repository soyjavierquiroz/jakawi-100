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
        return (new MailMessage)->subject('Tu compra JAKAWI está confirmada')
            ->line('Confirmamos tu pago de '.$this->product.'. Tu compra está asociada a tu cuenta gratuita JAKAWI.')
            ->line($this->prepared ? 'Preparamos tu cuenta. Elige tu contraseña para acceder; no necesitas repetir tus datos ni tu compra.' : 'Usa tu cuenta JAKAWI de siempre para continuar.')
            ->action($this->prepared ? 'ACTIVAR MI ACCESO' : 'CONTINUAR EN JAKAWI', $this->url)
            ->line('Si el enlace vence, recupera tu acceso con este mismo correo. Tu compra se conserva.');
    }
}
