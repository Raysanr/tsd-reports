<?php

namespace App\Support;

/**
 * An order's delivery province, under the name the RTS Heatmap's shapes use
 * (public/data/ph-provinces.json). Read from Pancake's shipping_address.
 * Pancake's own list (GET /geo/provinces?country_code=63, 2026-12-26) has one
 * Maguindanao, and its "Manila" is the whole of Metro Manila.
 *
 * orders.province: a name below, '' = checked and Pancake has none,
 * null = not checked yet (BackfillOrderProvinces fills these in).
 */
class OrderProvince
{
    /** Pancake province id => name. */
    public const BY_ID = [
        '63_598' => 'Abra',
        '63_513' => 'Agusan del Norte',
        '63_701' => 'Agusan del Sur',
        '63_595' => 'Aklan',
        '63_402' => 'Albay',
        '63_278' => 'Antique',
        '63_700' => 'Apayao',
        '63_22' => 'Aurora',
        '63_394' => 'Basilan',
        '63_1' => 'Bataan',
        '63_797' => 'Batanes',
        '63_108' => 'Batangas',
        '63_695' => 'Benguet',
        '63_867' => 'Biliran',
        '63_137' => 'Bohol',
        '63_623' => 'Bukidnon',
        '63_761' => 'Bulacan',
        '63_869' => 'Cagayan',
        '63_615' => 'Camarines Norte',
        '63_374' => 'Camarines Sur',
        '63_48' => 'Camiguin',
        '63_196' => 'Capiz',
        '63_870' => 'Catanduanes',
        '63_826' => 'Cavite',
        '63_8' => 'Cebu',
        '63_170' => 'Cotabato',
        '63_48010' => 'Davao Occidental',
        '63_807' => 'Davao Oriental',
        '63_882' => 'Davao de Oro',
        '63_773' => 'Davao del Norte',
        '63_738' => 'Davao del Sur',
        '63_640' => 'Dinagat Islands',
        '63_791' => 'Eastern Samar',
        '63_428' => 'Guimaras',
        '63_743' => 'Ifugao',
        '63_473' => 'Ilocos Norte',
        '63_682' => 'Ilocos Sur',
        '63_151' => 'Iloilo',
        '63_305' => 'Isabela',
        '63_719' => 'Kalinga',
        '63_32' => 'La Union',
        '63_904' => 'Laguna',
        '63_691' => 'Lanao del Norte',
        '63_163' => 'Lanao del Sur',
        '63_199' => 'Leyte',
        '63_516' => 'Maguindanao',
        '63_880' => 'Marinduque',
        '63_626' => 'Masbate',
        '63_219' => 'Metro Manila',
        '63_283' => 'Misamis Occidental',
        '63_386' => 'Misamis Oriental',
        '63_464' => 'Mountain Province',
        '63_396' => 'Negros Occidental',
        '63_411' => 'Negros Oriental',
        '63_575' => 'Northern Samar',
        '63_198' => 'Nueva Ecija',
        '63_859' => 'Nueva Vizcaya',
        '63_136' => 'Occidental Mindoro',
        '63_673' => 'Oriental Mindoro',
        '63_811' => 'Palawan',
        '63_779' => 'Pampanga',
        '63_247' => 'Pangasinan',
        '63_397' => 'Quezon',
        '63_506' => 'Quirino',
        '63_993' => 'Rizal',
        '63_763' => 'Romblon',
        '63_600' => 'Samar',
        '63_581' => 'Sarangani',
        '63_680' => 'Siquijor',
        '63_662' => 'Sorsogon',
        '63_995' => 'South Cotabato',
        '63_976' => 'Southern Leyte',
        '63_189' => 'Sultan Kudarat',
        '63_596' => 'Sulu',
        '63_829' => 'Surigao del Norte',
        '63_115' => 'Surigao del Sur',
        '63_225' => 'Tarlac',
        '63_965' => 'Tawi-Tawi',
        '63_803' => 'Zambales',
        '63_480' => 'Zamboanga Sibugay',
        '63_800' => 'Zamboanga del Norte',
        '63_427' => 'Zamboanga del Sur',
    ];

    /** Other spellings a province_name can carry when its id is missing or new. */
    private const ALIASES = [
        'manila' => 'Metro Manila', 'ncr' => 'Metro Manila', 'national capital region' => 'Metro Manila',
        'western samar' => 'Samar', 'north cotabato' => 'Cotabato', 'compostela valley' => 'Davao de Oro',
        'maguindanao del norte' => 'Maguindanao', 'maguindanao del sur' => 'Maguindanao',
    ];

    public static function fromRaw(array $raw): string
    {
        $address = is_array($raw['shipping_address'] ?? null) ? $raw['shipping_address'] : [];

        return self::fromName((string) ($address['province_name'] ?? '')) ?: (self::BY_ID[(string) ($address['province_id'] ?? '')] ?? '');
    }

    private static function fromName(string $name): string
    {
        $key = self::key($name);
        foreach (self::BY_ID as $province) {
            if (self::key($province) === $key) {
                return $province;
            }
        }

        return self::ALIASES[$key] ?? '';
    }

    private static function key(string $name): string
    {
        return trim(preg_replace('/[\s-]+/', ' ', strtolower($name)));
    }
}
