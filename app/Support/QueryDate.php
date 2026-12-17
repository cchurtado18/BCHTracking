<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Http\Request;
use Throwable;

class QueryDate
{
    public static function parse(Request $request, string $key): ?Carbon
    {
        $raw = $request->input($key);
        if (! is_string($raw) && ! is_numeric($raw)) {
            return null;
        }

        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Filtra una columna de fecha/hora por días tal como los ve el usuario
     * (zona horaria de pantalla), no por el día en UTC de la base de datos.
     * Así un paquete recibido a las 9 pm en Miami cuenta para ese día y no para el siguiente.
     * Fechas vacías o inválidas se ignoran.
     */
    public static function applyLocalDateRange(BuilderContract $query, string $column, mixed $from, mixed $to): void
    {
        $displayTz = config('app.display_timezone') ?: 'America/New_York';
        $storageTz = config('app.timezone') ?: 'UTC';

        $start = self::localDay($from, $displayTz)?->startOfDay()->setTimezone($storageTz);
        $end = self::localDay($to, $displayTz)?->endOfDay()->setTimezone($storageTz);

        if ($start && $end && $start->gt($end)) {
            [$start, $end] = [
                self::localDay($to, $displayTz)->startOfDay()->setTimezone($storageTz),
                self::localDay($from, $displayTz)->endOfDay()->setTimezone($storageTz),
            ];
        }

        if ($start) {
            $query->where($column, '>=', $start->format('Y-m-d H:i:s'));
        }
        if ($end) {
            $query->where($column, '<=', $end->format('Y-m-d H:i:s'));
        }
    }

    private static function localDay(mixed $value, string $tz): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', trim($value), $tz);
        } catch (Throwable) {
            return null;
        }
    }
}
