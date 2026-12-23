<?php

namespace Fleetbase\Pallet\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** What a customer gets about an order: the confirmation, again when it changed, and the question about a substitute. */
class SalesMail
{
    /** @param iterable<SalesOrder> $orders */
    public static function pdf(iterable $orders): string
    {
        if (!class_exists(Pdf::class)) {
            throw new \RuntimeException('PDFs cannot be made on this server.');
        }

        return self::print('sales-order-pdf', ['papers' => collect($orders)->map(fn ($order) => SalesDocument::paper($order))->values()->all()]);
    }

    /** A view of Pallet's as a numbered A4 PDF. */
    public static function print(string $view, array $with): string
    {
        $pdf = Pdf::loadHTML(view()->file(__DIR__ . "/../../resources/views/{$view}.blade.php", $with)->render())->setPaper('a4');
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $dompdf->getCanvas()->page_text(506, 808, 'Page {PAGE_NUM} of {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.32, 0.38, 0.47]);

        return $dompdf->output();
    }

    private static function company(SalesOrder $order): string
    {
        return PalletSettings::get('purchasing.pdf.company_name') ?: (string) DB::table('companies')->where('uuid', $order->company_uuid)->value('name');
    }

    private static function answerTo(): ?string
    {
        return DB::table('users')->where('uuid', session('user'))->value('email');
    }

    /** Sends the confirmation, or the updated one. Returns where it went, or null when it did not; the order's activity says which. */
    public static function confirm(SalesOrder $order, bool $isUpdate = false): ?string
    {
        $contact = Backorders::contact($order);
        $to      = $contact['email'] ?? null;
        if (!filter_var((string) $to, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $company = self::company($order);
        $first   = Str::before((string) $contact['name'], ' ') ?: 'there';
        $isOver  = $order->status === 'cancelled';
        $subject = match (true) {
            $isOver   => "Order {$order->order_number} is cancelled",
            $isUpdate => "Your order {$order->order_number} changed",
            default   => "Your order {$order->order_number} with {$company}",
        };
        $ships = $order->expected_delivery_at ? ' It ships by ' . \Illuminate\Support\Carbon::parse($order->expected_delivery_at)->format('M j') . '.' : '';
        $text  = "Hi {$first}, " . match (true) {
            $isOver   => "order {$order->order_number} is cancelled and nothing more will ship.",
            $isUpdate => "order {$order->order_number} changed. The order as it stands now is attached.{$ships}",
            default   => "thank you for your order. It is attached as we have it.{$ships}",
        } . "\n\nRegards, {$company}";
        try {
            $files = $isOver ? [] : [['name' => "{$order->order_number}.pdf", 'mime' => 'application/pdf', 'content' => self::pdf([$order])]];
            Mail::to($to)->send(new PurchaseOrderMail($subject, $text, $files, null, self::answerTo()));
        } catch (\Throwable $failed) {
            report($failed);
            Selling::log($order, 'Email failed', 'emails', ['to' => $to, 'subject' => $subject, 'error' => Str::limit($failed->getMessage(), 200)]);

            return null;
        }
        $order->forceFill(['confirmed_at' => now(), 'confirmed_to' => $to])->saveQuietly();
        Selling::log($order, 'Emailed', 'emails', ['to' => $to, 'subject' => $subject]);

        return $to;
    }

    /** Asks the customer whether another product will do. Throws when it does not go out, so nothing is offered that nobody was asked about. */
    public static function substitute(SalesOrder $order, SalesOrderItem $item): void
    {
        $offer = $item->decision['substitute'];
        $was   = $offer['original'];
        $now   = Selling::line($item->loadMissing(['product', 'variant']));
        $until = \Illuminate\Support\Carbon::parse($offer['reply_by'])->format('M j, H:i');
        $first = Str::before((string) $offer['asked_to']['name'], ' ') ?: 'there';
        $text  = "Hi {$first}, we are short of {$was['units']} × {$was['name']} ({$was['sku']}) on your order {$order->order_number}. We can send {$now['quantity']} × {$now['name']} ({$now['sku']}) instead, at the same price.\n\nPlease answer by {$until}. If we do not hear from you, the original product follows when it is back in stock.\n\nRegards, " . self::company($order);
        try {
            Mail::to($offer['asked_to']['email'])->send(new PurchaseOrderMail("A substitute on your order {$order->order_number}", $text, [], ['url' => url(config('pallet.api.routing.prefix', 'pallet') . "/sales-substitutes/{$offer['token']}"), 'label' => 'Answer'], self::answerTo()));
        } catch (\Throwable $failed) {
            report($failed);
            throw new \RuntimeException('The email did not go out, so nothing was offered. ' . Str::limit($failed->getMessage(), 160));
        }
    }
}
