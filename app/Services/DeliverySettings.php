<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fardar rate card, sender details per brand, and the area of each city.
 * Defaults come from Fardar quotation 260706/22 (6 July 2026) and the invoice letterheads.
 */
class DeliverySettings
{
    public const ZONES = [
        'colombo' => 'Colombo 1-15',
        'suburbs' => 'Suburbs',
        'outstation' => 'Outstation',
        'remote' => 'Remote area',
    ];

    public const BRANDS = [
        'printworks' => 'Printworks',
        'safetysign' => 'Safety Sign',
    ];

    /** Branch towns listed in the quotation. It does not say which area each one is in. */
    private const TOWNS = 'Akurana, Ambalangoda, Ampara, Angunakolapelassa, Anuradhapura, Awissawella, Baddegama, Badulla, Balangoda, Bandarawela, Batticaloa, Biyagama, Chilaw, Dambulla, Dehiattakandiya, Dharga Town, Digana, Divulapitiya, Eheliyagoda, Embilipitiya, Galle, Gampola, Hanwella, Hatton, Higurakgoda, Homagama, Horana, Imaduwa, Jaffna, Kahawatta, Kalawana, Kalmunei, Kalutara, Kandy, Kantale, Katunayake, Kebithigollewa, Kegalle, Kekirawa, Kilinochchi, Kodikamam, Kohuwala, Kotte, Kuliyapitiya, Kurunegala, Mahawa, Mahiyanganaya, Malabe, Mannar, Matale, Matara, Matugama, Mawanella, Mawathagama, Medawachchiya, Melsiripura, Monaragala, Morawaka, Mullaitivu, Narammala, Negombo, Nikaweratiya, Nuwara Eliya, Panadura, Pannipitiya, Pasyala, Peradeniya, Pilimathalawa, Piliyandala, Polonnaruwa, Pottuvil, Puttalam, Ranna, Ratmalana, Rathnapura, Rikillagaskada, Siyabalanduwa, Thambuththegama, Tissamaharama, Trincomalee, Udahamulla, Uragasmanhandiya, Valaichchenai, Vavuniya, Walapane, Walasmulla, Wariyapola, Wattala, Welimada, Wellampitiya, Wellawaya, Wennappuwa, Yakkala, Yatiyanthota';

    public static function defaults(): array
    {
        $cities = ['Colombo' => 'colombo'];
        foreach (range(1, 15) as $n) {
            $cities['Colombo '.$n] = 'colombo';
        }
        foreach (explode(', ', self::TOWNS) as $town) {
            $cities[$town] = null;
        }

        $address = '1st Floor, No. 210/15, New Kandy Road, Biyagama';

        return [
            'rates' => [
                'colombo' => ['first' => 350, 'extra' => 100],
                'suburbs' => ['first' => 400, 'extra' => 100],
                'outstation' => ['first' => 450, 'extra' => 100],
                'remote' => ['first' => 500, 'extra' => 100],
            ],
            'cod_over' => 25000,
            'cod_percent' => 3,
            'volume_divisor' => 5000,
            'tax_percent' => 0,
            'senders' => [
                'printworks' => [
                    'name' => 'Printworks.lk', 'address' => $address,
                    'phone' => '070 666 8885', 'email' => 'sales@printworks.lk',
                ],
                'safetysign' => [
                    'name' => 'Safetysign.lk', 'address' => $address,
                    'phone' => '070 666 8884', 'email' => 'info@safetysign.lk',
                ],
            ],
            'cities' => $cities,
        ];
    }

    public static function get(int $businessId): array
    {
        $saved = [];
        if (Schema::hasTable('delivery_settings')) {
            $json = DB::table('delivery_settings')->where('business_id', $businessId)->value('data');
            $saved = $json ? (json_decode($json, true) ?: []) : [];
        }

        // Top level keys are always saved whole, so a saved one replaces its default.
        return array_merge(self::defaults(), $saved);
    }

    public static function save(int $businessId, array $settings): void
    {
        ksort($settings['cities'], SORT_NATURAL | SORT_FLAG_CASE);
        DB::table('delivery_settings')->updateOrInsert(
            ['business_id' => $businessId],
            ['data' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    /** Once staff pick the area of a city it is filled in next time. */
    public static function rememberZone(int $businessId, string $city, string $zone): void
    {
        $settings = self::get($businessId);
        $name = self::cityName($settings, $city) ?? trim($city);
        if (! empty($settings['cities'][$name])) {
            return; // an area set earlier is only changed in Delivery settings
        }
        $settings['cities'][$name] = $zone;
        self::save($businessId, $settings);
    }

    /** The listed spelling of a city, ignoring upper and lower case. */
    public static function cityName(array $settings, string $city): ?string
    {
        foreach (array_keys($settings['cities']) as $name) {
            if (strcasecmp((string) $name, trim($city)) === 0) {
                return (string) $name;
            }
        }

        return null;
    }

    public static function brand(?string $brand): string
    {
        $brand = strtolower(trim((string) $brand));

        return isset(self::BRANDS[$brand]) ? $brand : 'printworks';
    }

    /** Logo as a data URI, so it always prints. */
    public static function logo(string $brand): ?string
    {
        $file = public_path($brand === 'safetysign' ? 'images/safetysignlogo.jpeg' : 'images/printworks_logo.png');
        if (! is_file($file)) {
            return null;
        }

        return 'data:'.(mime_content_type($file) ?: 'image/png').';base64,'.base64_encode(file_get_contents($file));
    }
}
