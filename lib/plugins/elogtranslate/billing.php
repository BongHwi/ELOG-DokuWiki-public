<?php

/** Monetary amounts and rates are stored as integer millionths of a US dollar. */
final class ElogTranslationBilling
{
    private const UNITS_PER_RATE = 1000000;

    public static function micros(mixed $amount): ?int
    {
        if (!is_string($amount) && !is_int($amount)) return null;
        if (!preg_match('/\A(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,6}))?\z/', (string)$amount, $parts)) return null;
        return (int)$parts[1] * self::UNITS_PER_RATE + (int)str_pad($parts[2] ?? '', 6, '0');
    }

    public static function cost(array $profile, array $usage): ?int
    {
        $metrics = $profile['type'] === 'google'
            ? ['billed_characters' => 'character_rate_micros']
            : ['input_tokens' => 'input_rate_micros', 'output_tokens' => 'output_rate_micros'];
        $total = 0;
        $priced = false;
        foreach ($metrics as $metric => $rateField) {
            $rate = $profile[$rateField];
            if ($rate === null) continue;
            $priced = true;
            if ($rate === 0) continue;
            if (!isset($usage[$metric])) return null;
            // Rates are bounded to USD 10,000 per million and quantities to 10 million.
            $total += $rate * $usage[$metric];
        }
        return $priced ? intdiv($total + self::UNITS_PER_RATE - 1, self::UNITS_PER_RATE) : null;
    }
}
