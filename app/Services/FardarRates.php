<?php

namespace App\Services;

/**
 * What Fardar charges for a parcel, from the rate card in Delivery settings.
 * Fardar has no price API, so this follows their quotation:
 *  - the heavier of actual weight and length x width x height / 5000 is billed
 *  - part of a kg is billed as a full kg
 *  - COD above the limit has a commission on the whole COD amount
 */
class FardarRates
{
    public static function quote(array $settings, string $zone, float $weight, float $length, float $width, float $height, float $cod): array
    {
        $rate = $settings['rates'][$zone];
        $volumeWeight = round($length * $width * $height / max(1, (float) $settings['volume_divisor']), 3);
        $billed = (int) max(1, ceil(round(max($weight, $volumeWeight), 3)));

        $extraKg = $billed - 1;
        $extra = $extraKg * (float) $rate['extra'];
        $tax = 1 + (float) $settings['tax_percent'] / 100;

        $courierFee = round(((float) $rate['first'] + $extra) * $tax, 2);
        $commission = $cod > (float) $settings['cod_over']
            ? round($cod * (float) $settings['cod_percent'] / 100 * $tax, 2)
            : 0.0;

        return [
            'volume_weight' => $volumeWeight,
            'billed_weight' => $billed,
            'by_volume' => $volumeWeight > $weight,
            'first' => (float) $rate['first'],
            'extra_kg' => $extraKg,
            'extra' => $extra,
            'courier_fee' => $courierFee,
            'cod_commission' => $commission,
            'total' => round($courierFee + $commission, 2),
        ];
    }
}
