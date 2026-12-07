<?php

namespace App\Services\Report;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Rentang tanggal rekap. Batas dihitung di aplikasi dalam zona waktu aplikasi (WIB), bukan dengan
 * NOW() database (temuan T6-7): awal 00:00:00 s.d. akhir 23:59:59.
 */
final class ReportPeriod
{
    public const PRESETS = [
        '7d' => '7 Hari',
        '30d' => '30 Hari',
        '90d' => '90 Hari',
    ];

    public const DEFAULT_PRESET = '30d';

    private function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly string $preset,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $start = self::parseDate($request->query('start'));
        $end = self::parseDate($request->query('end'));

        if ($start && $end) {
            if ($start->greaterThan($end)) {
                [$start, $end] = [$end, $start];
            }

            // Batasi 2 tahun agar kueri tetap ringan.
            return new self($start->max($end->subYears(2))->startOfDay(), $end->endOfDay(), 'custom');
        }

        $preset = $request->query('preset');

        return self::preset(is_string($preset) && isset(self::PRESETS[$preset]) ? $preset : self::DEFAULT_PRESET);
    }

    public static function preset(string $preset): self
    {
        $days = (int) rtrim($preset, 'd');
        $today = CarbonImmutable::today();

        return new self($today->subDays($days - 1)->startOfDay(), $today->endOfDay(), $preset);
    }

    public static function between(string $start, string $end): self
    {
        return new self(CarbonImmutable::parse($start)->startOfDay(), CarbonImmutable::parse($end)->endOfDay(), 'custom');
    }

    /** Tanggal 1 bulan berjalan s.d. akhir hari ini, untuk kartu "bulan ini". */
    public static function monthToDate(): self
    {
        $today = CarbonImmutable::today();

        return new self($today->startOfMonth(), $today->endOfDay(), 'custom');
    }

    /** Periode sebelumnya dengan panjang yang sama, untuk pembanding. */
    public function previous(): self
    {
        $days = (int) $this->start->diffInDays($this->end->startOfDay()) + 1;

        return new self($this->start->subDays($days), $this->start->subSecond(), $this->preset);
    }

    /** @return array<string, string> parameter URL untuk mempertahankan filter */
    public function query(): array
    {
        return $this->preset === 'custom'
            ? ['start' => $this->start->toDateString(), 'end' => $this->end->toDateString()]
            : ['preset' => $this->preset];
    }

    public function label(): string
    {
        return $this->start->translatedFormat('d M Y').' – '.$this->end->translatedFormat('d M Y');
    }

    /** @return array{0: string, 1: string} */
    public function bounds(): array
    {
        return [$this->start->toDateTimeString(), $this->end->toDateTimeString()];
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        // Tolak tanggal yang "meluber" seperti 2026-13-45.
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
