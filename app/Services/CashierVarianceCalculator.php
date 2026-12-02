<?php

namespace App\Services;

use InvalidArgumentException;

class CashierVarianceCalculator
{
    /**
     * @return array{amount: string, classification: string}
     */
    public function calculate(string $expected, string $actual): array
    {
        $varianceCents = $this->toCents($expected) - $this->toCents($actual);

        return [
            'amount' => $this->fromCents($varianceCents),
            'classification' => match (true) {
                $varianceCents > 0 => 'shortage',
                $varianceCents < 0 => 'surplus',
                default => 'balanced',
            },
        ];
    }

    public function negate(string $amount): string
    {
        return $this->fromCents(-$this->toCents($amount));
    }

    public function format(float|string $amount): string
    {
        return $this->fromCents($this->toCents((string) $amount));
    }

    /**
     * Split an amount into equal cent shares. Any leftover cent goes to the
     * earliest shares so the shares add back to the original amount.
     *
     * @return list<string>
     */
    public function splitEqually(string $amount, int $count): array
    {
        if ($count < 1) {
            throw new InvalidArgumentException('A shortage must be split across at least one cashier.');
        }

        $cents = $this->toCents($amount);
        $sign = $cents < 0 ? -1 : 1;
        $absolute = abs($cents);
        $base = intdiv($absolute, $count);
        $remainder = $absolute % $count;
        $shares = [];

        for ($index = 0; $index < $count; $index++) {
            $share = $base + ($index < $remainder ? 1 : 0);
            $shares[] = $this->fromCents($sign * $share);
        }

        return $shares;
    }

    private function toCents(string $amount): int
    {
        $normalized = str_replace([',', ' '], '', trim($amount));

        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $normalized)) {
            throw new InvalidArgumentException('Amounts must contain no more than two decimal places.');
        }

        $negative = str_starts_with($normalized, '-');
        $unsigned = ltrim($normalized, '-');
        [$whole, $decimal] = array_pad(explode('.', $unsigned, 2), 2, '');
        $cents = ((int) $whole * 100) + (int) str_pad($decimal, 2, '0');

        return $negative ? -$cents : $cents;
    }

    private function fromCents(int $cents): string
    {
        $prefix = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return sprintf('%s%d.%02d', $prefix, intdiv($absolute, 100), $absolute % 100);
    }
}
