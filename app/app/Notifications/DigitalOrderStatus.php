<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalOrderStatus extends Notification
{
    public function __construct(public string $product, public string $reference, public string $amount, public string $url, public string $stage = 'confirmation') {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $ready = $this->stage === 'ready';
        $receipt = $this->stage === 'receipt';
        $guest = $this->stage === 'confirmation';
        return (new MailMessage)
            ->subject($ready ? 'Tu aplicación JAKAWI está disponible' : ($receipt ? 'Comprobante recibido · '.$this->reference : 'Tu compra en JAKAWI · '.$this->reference))
            ->greeting('Hola')
            ->line($this->product.' · '.$this->amount)
            ->line('Pedido '.$this->reference)
            ->line($ready ? 'Verificamos el ingreso bancario. Tu acceso está disponible en Mis productos digitales.' : ($receipt ? 'Recibimos tu comprobante. Estamos verificando el pago.' : 'Conservamos tu pedido. Verificaremos el pago para activar tu aplicación.'))
            ->action($ready ? 'Abrir mis productos' : ($guest ? 'Ver mi compra y verificar mi correo' : 'Ver el estado de mi compra'), $this->url)
            ->line(($ready || $this->stage === 'order') ? 'Ingresa con tu cuenta JAKAWI.' : ($receipt ? 'Puedes consultar el estado de tu compra desde tu enlace personal. No lo compartas.' : 'Este enlace personal vence en 48 horas. Ábrelo y confirma tu correo para completar tu acceso. No lo compartas.'));
    }
}
