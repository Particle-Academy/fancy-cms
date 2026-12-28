<?php

declare(strict_types=1);

namespace FancyCms\Render;

use FancyCms\Data\PageInputs;

/**
 * The PHP twin of fancy-cms-ui's render/date-format.ts, byte for byte.
 *
 * Not IntlDateFormatter, for the reason NumberFormat gives: its wording follows
 * the ICU build PHP was linked against. The words here are fixed tables, the
 * same in both packages. No DateTime either: the calendar date WRITTEN in the
 * value is the one printed, so no time zone can move it by a day.
 *
 * @internal
 */
final class DateFormat
{
    private const STYLES = ['short', 'medium', 'long'];

    /**
     * Per language, a pattern for each style and the month names it uses. {D}
     * and {M} are plain numbers, {DD} and {MM} two digits, {MMM} the
     * abbreviated month and {MMMM} the full one.
     */
    private const LOCALES = [
        'en' => [
            // ISO: the all-digit form every English reader takes the same way.
            'short' => '{Y}-{MM}-{DD}',
            'medium' => '{MMM} {D}, {Y}',
            'long' => '{MMMM} {D}, {Y}',
            'abbreviated' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            'full' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        ],
        'es' => [
            'short' => '{D}/{M}/{Y}',
            'medium' => '{D} {MMM} {Y}',
            'long' => '{D} de {MMMM} de {Y}',
            'abbreviated' => ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sept', 'oct', 'nov', 'dic'],
            'full' => ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
        ],
        'de' => [
            'short' => '{DD}.{MM}.{Y}',
            'medium' => '{D}. {MMM} {Y}',
            'long' => '{D}. {MMMM} {Y}',
            'abbreviated' => ['Jan.', 'Feb.', 'März', 'Apr.', 'Mai', 'Juni', 'Juli', 'Aug.', 'Sept.', 'Okt.', 'Nov.', 'Dez.'],
            'full' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        ],
        'ru' => [
            'short' => '{DD}.{MM}.{Y}',
            'medium' => '{D} {MMM} {Y} г.',
            'long' => '{D} {MMMM} {Y} г.',
            'abbreviated' => ['янв.', 'февр.', 'мар.', 'апр.', 'мая', 'июн.', 'июл.', 'авг.', 'сент.', 'окт.', 'нояб.', 'дек.'],
            'full' => ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
        ],
        'zh' => ['short' => '{Y}/{M}/{D}', 'medium' => '{Y}年{M}月{D}日', 'long' => '{Y}年{M}月{D}日', 'abbreviated' => [], 'full' => []],
    ];

    /** What may follow the calendar date: T or a space, hh:mm, optional seconds and fraction, optional Z or offset. */
    private const TIME = '/\A[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,](\d+))?)?(?:Z|([+-])(\d{2}):?(\d{2}))?\z/';

    /** A page's `meta.locale` as a built-in language: the tag's own language (`de-AT` is `de`), or English. */
    public static function locale(mixed $raw): string
    {
        if (! is_string($raw) || preg_match('/\A([A-Za-z]{2,3})(?:[-_][A-Za-z0-9]{1,8})*\z/', $raw, $m) !== 1) {
            return 'en';
        }
        $language = strtolower($m[1]);

        return isset(self::LOCALES[$language]) ? $language : 'en';
    }

    /** A column's `dateStyle`, or medium. */
    public static function style(mixed $raw): string
    {
        return in_array($raw, self::STYLES, true) ? $raw : 'medium';
    }

    /**
     * The date as text, or null when the value is not a real date (a table then
     * prints it unformatted). `$style` and `$locale` come from the two methods above.
     */
    public static function format(mixed $value, string $style = 'medium', string $locale = 'en'): ?string
    {
        $d = self::parse($value);
        if ($d === null) {
            return null;
        }
        $words = self::LOCALES[$locale];

        return strtr($words[$style], [
            '{Y}' => $d['year'],
            '{M}' => (string) $d['month'],
            '{MM}' => sprintf('%02d', $d['month']),
            '{MMM}' => $words['abbreviated'][$d['month'] - 1] ?? '',
            '{MMMM}' => $words['full'][$d['month'] - 1] ?? '',
            '{D}' => (string) $d['day'],
            '{DD}' => sprintf('%02d', $d['day']),
        ]);
    }

    /**
     * Where a value falls in time, as [seconds, nanoseconds] to compare, or null
     * when it is not a date. A date without a time is the start of its day, and
     * a value without an offset counts as UTC.
     *
     * @return array{0:int,1:int}|null
     */
    public static function instant(mixed $value): ?array
    {
        $d = self::parse($value);
        if ($d === null) {
            return null;
        }
        // Days in the Gregorian calendar, counting years from March so that a leap day comes last.
        $y = (int) $d['year'] - ($d['month'] <= 2 ? 1 : 0);
        $days = 365 * $y + (int) floor($y / 4) - (int) floor($y / 100) + (int) floor($y / 400) + intdiv(153 * (($d['month'] + 9) % 12) + 2, 5) + $d['day'];

        return [$days * 86400 + $d['seconds'], $d['nanos']];
    }

    /**
     * A calendar date (2026-12-03) or an ISO date-time; null for anything that is not a real one.
     *
     * @return array{year:string,month:int,day:int,seconds:int,nanos:int}|null seconds: from the start of the written day, less the offset
     */
    private static function parse(mixed $value): ?array
    {
        if (! is_string($value) || ! PageInputs::isIsoDate($date = substr($value, 0, 10))) {
            return null;
        }
        $parsed = ['year' => substr($date, 0, 4), 'month' => (int) substr($date, 5, 2), 'day' => (int) substr($date, 8, 2), 'seconds' => 0, 'nanos' => 0];
        if (strlen($value) === 10) {
            return $parsed;
        }
        if (preg_match(self::TIME, substr($value, 10), $m) !== 1) {
            return null;
        }
        $n = static fn (int $i): int => (int) ($m[$i] ?? 0);
        // Second 60 is a leap second.
        if ($n(1) > 23 || $n(2) > 59 || $n(3) > 60 || $n(6) > 23 || $n(7) > 59) {
            return null;
        }
        $offset = ($n(6) * 3600 + $n(7) * 60) * (($m[5] ?? '') === '-' ? -1 : 1);

        return ['seconds' => $n(1) * 3600 + $n(2) * 60 + $n(3) - $offset, 'nanos' => (int) str_pad(substr($m[4] ?? '', 0, 9), 9, '0')] + $parsed;
    }
}
