<?php

namespace Fleetbase\Pallet\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** A purchase order, or a reminder about one, for its supplier: plain text with the files attached. */
class PurchaseOrderMail extends Mailable
{
    use Queueable;

    /**
     * @param array<int, array{name: string, mime: string, content: string}> $files
     * @param array{url: string, label: string}|null                         $link
     */
    public function __construct(public string $title, public string $text, public array $files = [], public ?array $link = null, public ?string $answerTo = null)
    {
    }

    public function build(): self
    {
        $html = view()->file(__DIR__ . '/../../resources/views/purchase-mail.blade.php', ['title' => $this->title, 'text' => $this->text, 'link' => $this->link])->render();
        $mail = $this->subject($this->title)->html($html);
        $this->answerTo && $mail->replyTo($this->answerTo);
        foreach ($this->files as $file) {
            $mail->attachData($file['content'], $file['name'], ['mime' => $file['mime']]);
        }

        return $mail;
    }
}
