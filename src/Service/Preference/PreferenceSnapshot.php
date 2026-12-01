<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/OSL-3.0
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace MercadoPago\Service\Preference;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Canonical, non-personal financial identity of the exact outbound payload. */
final class PreferenceSnapshot
{
    /** Version 1 identified each cart rule by id; version 2 by its financial content. */
    public const LEGACY_VERSION = 1;
    public const VERSION = 2;

    /** Columns a cart rule row must carry to be described by its content (version 2). */
    private const CONTENT_RULE_KEYS = ['code', 'free_shipping', 'gift_product', 'gift_product_attribute',
        'partial_use', 'reduction_amount', 'reduction_tax', 'reduction_currency'];

    /** Snapshot version stored in a persisted snapshot, or null when it is not a supported one. */
    public static function versionOf(mixed $json): ?int
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return in_array($version, [self::LEGACY_VERSION, self::VERSION], true) ? $version : null;
    }

    /**
     * Describe one applied cart rule for the snapshot.
     *
     * Version 2 keeps what the rule does to the order (code, amount, free shipping, gift) and
     * leaves out its id: a store process that disables a voucher and associates an identical
     * copy (same code, same effect) must not block an order whose payment matches the cart.
     * Version 1 is kept for snapshots persisted before the upgrade.
     */
    public static function rule(array $rule, string $currency, int $version = self::VERSION): array
    {
        $amount = self::money($rule['value_real'] ?? $rule['value'] ?? 0, $currency);
        if ($version === self::LEGACY_VERSION) {
            return ['id' => (int) ($rule['id_cart_rule'] ?? 0), 'amount' => $amount];
        }
        if ($version !== self::VERSION) {
            throw new \DomainException('Unsupported snapshot version');
        }
        // A row from Cart::getCartRules() always carries these columns. A missing one would
        // silently read as '' / false / 0 and let different rules collapse into the same hash,
        // so an incomplete row is a financial mismatch, never an equal rule.
        foreach (self::CONTENT_RULE_KEYS as $key) {
            if (!array_key_exists($key, $rule)) {
                throw new \DomainException('Incomplete cart rule for the snapshot');
            }
        }

        // PrestaShop issues a residual voucher when an amount voucher with partial use is worth
        // more than it discounts. That is an effect of the order, so the inputs that decide it
        // are part of the identity, and only when they can matter (amount rule with partial use).
        // The nominal value is in the voucher's own currency, so it is kept at the precision of the
        // `reduction_amount` column (6 decimals), never rounded to the cart currency: with a CLP cart,
        // USD 10.10 and USD 10.40 would otherwise collapse into the same value and leave different
        // leftovers.
        $residual = (bool) $rule['partial_use'] && (float) $rule['reduction_amount'] > 0;

        return [
            'code' => (string) $rule['code'],
            'amount' => $amount,
            'free_shipping' => (bool) $rule['free_shipping'],
            'gift_product' => (int) $rule['gift_product'],
            'gift_product_attribute' => (int) $rule['gift_product_attribute'],
            'partial_use' => $residual,
            'nominal' => number_format($residual ? self::numericAmount($rule['reduction_amount']) : 0.0, 6, '.', ''),
            'nominal_tax_included' => $residual && (bool) $rule['reduction_tax'],
            'nominal_currency' => $residual ? (int) $rule['reduction_currency'] : 0,
        ];
    }

    public static function money(mixed $value, string $currency): string
    {
        $amount = self::numericAmount($value);

        return number_format(\Tools::ps_round($amount, in_array($currency, ['CLP', 'COP'], true) ? 0 : 2), 6, '.', '');
    }

    private static function numericAmount(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value))
            || !is_numeric($value) || !is_finite((float) $value)
        ) {
            throw new \DomainException('Invalid snapshot amount');
        }

        return (float) $value;
    }

    public static function create(array $items, array $products, int $shopId, int $currencyId, string $currency, float $cartTotal, array $conditions, int $version = self::VERSION): array
    {
        if (!in_array($version, [self::LEGACY_VERSION, self::VERSION], true)) {
            throw new \DomainException('Unsupported snapshot version');
        }
        $lines = [];
        $total = 0.0;
        foreach ($items as $item) {
            // Preserve the exact outbound unit price; round only after quantity is applied.
            $price = number_format(self::numericAmount($item['unit_price'] ?? null), 6, '.', '');
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($quantity <= 0) {
                throw new \DomainException('Invalid snapshot quantity');
            }
            $synthetic = (string) ($item['title'] ?? '');
            $id = (string) ($item['id'] ?? '');
            if ($id === '' && !in_array($synthetic, ['Discount', 'Shipping', 'Wrapping', 'Difference'], true)) {
                throw new \DomainException('Unknown synthetic preference item');
            }
            $lines[] = ['id' => $id !== '' ? $id : $synthetic, 'quantity' => $quantity, 'unit_price' => $price];
            $total += (float) $price * $quantity;
        }
        $composition = [];
        foreach ($products as $product) {
            $row = [];
            foreach (['id_product', 'id_product_attribute', 'id_customization', 'quantity', 'id_tax_rules_group'] as $key) {
                $row[$key] = (int) ($product[$key] ?? 0);
            }
            foreach (['price', 'price_wt', 'rate', 'reduction_applies', 'reduction_without_tax'] as $key) {
                $row[$key] = number_format((float) ($product[$key] ?? 0), 6, '.', '');
            }
            $composition[] = $row;
        }
        $sort = static function (array &$rows): void {
            usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));
        };
        $sort($lines);
        $sort($composition);
        $sort($conditions['rules']);
        $expected = self::money($total, $currency);
        if ($items === [] || $shopId <= 0 || $currencyId <= 0 || (float) $expected <= 0
            || $expected !== self::money($cartTotal, $currency)
        ) {
            throw new \DomainException('Preference payload and cart totals differ');
        }
        $data = ['version' => $version, 'shop' => $shopId, 'currency_id' => $currencyId, 'currency' => $currency,
            'items' => $lines, 'products' => $composition, 'conditions' => $conditions];
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return ['snapshot_total' => $expected, 'snapshot_hash' => hash('sha256', $json),
            'snapshot_json' => $json, 'snapshot_shop' => $shopId, 'snapshot_currency' => $currencyId,
            'snapshot_currency_iso' => $currency];
    }
}
