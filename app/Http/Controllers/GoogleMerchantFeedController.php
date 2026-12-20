<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use XMLWriter;

class GoogleMerchantFeedController extends Controller
{
    private const GOOGLE_NAMESPACE = 'http://base.google.com/ns/1.0';

    public function __invoke(): Response
    {
        $baseUrl = rtrim((string) config('app.frontend_url', 'https://pyonea.com'), '/');
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', self::GOOGLE_NAMESPACE);
        $xml->startElement('channel');
        $xml->writeElement('title', 'Pyonea');
        $xml->writeElement('link', $baseUrl);
        $xml->writeElement('description', 'Pyonea products available in Myanmar');

        Product::query()
            ->approved()
            ->where('product_type', 'physical')
            ->whereHas('seller.sellerProfile', fn ($query) => $query
                ->whereIn('status', ['approved', 'active']))
            ->with([
                'activeVariants.optionValues.option',
                'options:id,product_id',
            ])
            ->chunkById(200, function ($products) use ($xml, $baseUrl): void {
                foreach ($products as $product) {
                    $variants = $product->activeVariants;

                    if ($product->options->isNotEmpty()) {
                        if ($variants->isEmpty()) {
                            continue;
                        }

                        foreach ($variants as $variant) {
                            $this->writeItem($xml, $product, $baseUrl, $variant);
                        }

                        continue;
                    }

                    $this->writeItem($xml, $product, $baseUrl);
                }
            });

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function writeItem(
        XMLWriter $xml,
        Product $product,
        string $baseUrl,
        ?ProductVariant $variant = null,
    ): void {
        $title = $this->plainText($product->name_mm ?: $product->name_en);
        $variantLabel = $variant ? $this->plainText($variant->label()) : '';
        $description = $this->plainText($product->description_mm ?: $product->description_en);
        $slug = trim((string) $product->slug_en);
        $imageUrl = ($variant ? $this->absoluteImageUrl($variant->image, $baseUrl) : null)
            ?? $this->primaryImageUrl($product, $baseUrl);

        if ($title === '' || $description === '' || $slug === '' || $imageUrl === '') {
            return;
        }

        if ($variantLabel !== '') {
            $title .= ' - '.$variantLabel;
        }

        $regularPrice = (float) ($variant?->price ?? $product->price);
        if ($regularPrice <= 0) {
            return;
        }

        $salePrice = null;
        if ($product->isCurrentlyOnSale()) {
            $salePrice = $variant
                ? (float) $product->resolveBuyerUnitPrice($regularPrice)['selling_price']
                : $product->getSellingPrice();

            if ($salePrice >= $regularPrice) {
                $salePrice = null;
            }
        }

        $itemUrl = $baseUrl.'/products/'.rawurlencode($slug).'?lang=my';
        $availability = (float) ($variant?->quantity ?? $product->quantity) > 0
            ? 'in_stock'
            : 'out_of_stock';
        $condition = str_starts_with((string) $product->condition, 'used_')
            ? 'used'
            : 'new';
        $rawBarcode = trim((string) $product->barcode);
        $barcode = preg_match('/^[0-9\s-]+$/', $rawBarcode)
            ? (preg_replace('/[\s-]+/', '', $rawBarcode) ?? '')
            : '';
        $gtin = in_array(strlen($barcode), [8, 12, 13, 14], true) ? $barcode : null;
        $brand = $this->plainText($product->brand);

        $xml->startElement('item');
        $this->writeGoogleElement($xml, 'id', $variant ? 'variant-'.$variant->id : 'product-'.$product->id);
        $this->writeGoogleElement($xml, 'title', $title);
        $this->writeGoogleElement($xml, 'description', $description);
        $this->writeGoogleElement($xml, 'link', $itemUrl);
        $this->writeGoogleElement($xml, 'image_link', $imageUrl);
        $this->writeGoogleElement($xml, 'availability', $availability);
        $this->writeGoogleElement($xml, 'price', $this->formatPrice($regularPrice));

        if ($salePrice !== null) {
            $this->writeGoogleElement($xml, 'sale_price', $this->formatPrice($salePrice));
        }

        $this->writeGoogleElement($xml, 'condition', $condition);

        if ($variant) {
            $this->writeGoogleElement($xml, 'item_group_id', 'product-'.$product->id);
            $this->writeVariantAttribute($xml, $variant, 'color');
            $this->writeVariantAttribute($xml, $variant, 'size');
        }

        if ($brand !== '') {
            $this->writeGoogleElement($xml, 'brand', $brand);
        }

        if ($gtin !== null) {
            $this->writeGoogleElement($xml, 'gtin', $gtin);
        } elseif ($brand === '') {
            $this->writeGoogleElement($xml, 'identifier_exists', 'no');
        }

        $xml->endElement();
    }

    private function writeVariantAttribute(XMLWriter $xml, ProductVariant $variant, string $type): void
    {
        foreach ($variant->optionValues as $optionValue) {
            if ($optionValue->option?->type !== $type) {
                continue;
            }

            $value = $this->plainText($optionValue->label ?: $optionValue->value);
            if ($value !== '') {
                $this->writeGoogleElement($xml, $type, $value);
            }

            return;
        }
    }

    private function primaryImageUrl(Product $product, string $baseUrl): string
    {
        $images = $product->images;
        if (! is_array($images) || $images === []) {
            return '';
        }

        if (! array_is_list($images)) {
            $images = [$images];
        }

        usort($images, fn ($left, $right) => (int) (is_array($right) && ! empty($right['is_primary']))
            <=> (int) (is_array($left) && ! empty($left['is_primary'])));

        foreach ($images as $image) {
            $url = $this->absoluteImageUrl($image, $baseUrl);
            if ($url !== null) {
                return $url;
            }
        }

        return '';
    }

    private function absoluteImageUrl(mixed $image, string $baseUrl): ?string
    {
        if (is_array($image)) {
            $image = $image['url'] ?? $image['path'] ?? null;
        }

        $path = trim((string) $image);
        if ($path === '') {
            return null;
        }

        if (! preg_match('#^https?://#i', $path)) {
            $path = Storage::disk('public')->url(ltrim($path, '/'));
            if (! preg_match('#^https?://#i', $path)) {
                $path = $baseUrl.'/'.ltrim($path, '/');
            }
        }

        $scheme = strtolower((string) parse_url($path, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($path, FILTER_VALIDATE_URL)
            ? $path
            : null;
    }

    private function plainText(mixed $value): string
    {
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function formatPrice(float $price): string
    {
        return number_format($price, 2, '.', '').' MMK';
    }

    private function writeGoogleElement(XMLWriter $xml, string $name, string $value): void
    {
        $xml->startElementNs('g', $name, self::GOOGLE_NAMESPACE);
        $xml->text($value);
        $xml->endElement();
    }
}
