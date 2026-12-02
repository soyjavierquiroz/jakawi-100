<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalOrderStatus extends Notification
{
    public function __construct(public string $product, public string $reference, public string $amount, public string $url, public string $stage = 'confirmation', public bool $automatic = false) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $ready = in_array($this->stage,['ready','restored'],true);
        $restricted = $this->stage === 'restricted';
        $receipt = $this->stage === 'receipt';
        $guest = $this->stage === 'confirmation';
        return (new MailMessage)
            ->subject($restricted ? 'Revisa el pago de tu pedido JAKAWI' : ($ready ? 'Tu aplicación JAKAWI está disponible' : ($receipt ? 'Comprobante recibido · '.$this->reference : 'Tu compra en JAKAWI · '.$this->reference)))
            ->greeting($restricted ? 'Revisemos tu pedido' : ($ready ? ($this->stage === 'restored' ? 'Tu acceso está disponible de nuevo' : '¡Pago confirmado!') : ($receipt ? 'Recibimos tu comprobante' : '¡Tu pedido está registrado!')))
            ->line($this->product.' · '.$this->amount)
            ->line('Pedido '.$this->reference)
            ->line($restricted ? 'Acceso temporalmente restringido. No pudimos conciliar el pago de este pedido. Contacta con soporte para revisarlo.' : ($ready ? ($this->stage === 'restored' ? 'Tu acceso fue restaurado. Ya puedes abrir tu aplicación desde Mi JAKAWI.' : '¡Tu aplicación está lista! Ya puedes acceder desde Mis productos digitales.') : ($receipt ? 'Recibimos tu comprobante. Estamos verificando el pago.' : ($this->automatic ? 'Conservamos tu pedido. Paga con el QR exclusivo de tu orden; la confirmación será automática.' : 'Conservamos tu pedido. Paga con QR y sube tu comprobante para validar tu pago.'))))
            ->action($ready ? 'DISFRUTAR MI COMPRA' : 'VER MI PEDIDO', $this->url)
            ->line(($ready || $restricted || $this->stage === 'order') ? 'Ingresa con tu cuenta JAKAWI.' : ($receipt ? 'Puedes consultar el estado de tu compra desde tu enlace personal. No lo compartas.' : 'Este enlace personal vence en 48 horas. Ábrelo y confirma tu correo para completar tu acceso. No lo compartas.'));
    }
}
