<?php

namespace Fleetbase\Pallet\Notifications;

use Fleetbase\Pallet\Models\Product;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Someone was named in a comment on a product. */
class ProductMention extends Notification
{
    public static string $name = 'Mentioned on a product';

    public static string $description = 'Someone mentioned you in a comment on a product.';

    public static string $package = 'pallet';

    public function __construct(public Product $product, public string $content, public string $author)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'subject' => ($this->author ?: 'Someone') . " mentioned you on {$this->product->name}",
            'message' => Str::limit($this->content, 240),
            'id'      => $this->product->public_id,
            'type'    => 'pallet.product_mention',
            'route'   => 'console.pallet.catalog.products.index.details',
        ];
    }
}
