<?php

namespace App\Support;

use Carbon\CarbonImmutable;

class CompanyAge
{
    public static function label(string $registeredOn, ?CarbonImmutable $today = null): ?string
    {
        $today = ($today ?? CarbonImmutable::now('Europe/Moscow'))->setTimezone('Europe/Moscow')->startOfDay();
        $registered = CarbonImmutable::createFromFormat('!d.m.Y', $registeredOn, 'Europe/Moscow');
        if (!$registered || $registered->greaterThan($today)) return null;
        $years = (int) $registered->diffInYears($today);
        if ($years === 0) return 'Работаем меньше года';
        $ending = ($years % 100 >= 11 && $years % 100 <= 14) ? 'лет'
            : match ($years % 10) { 1 => 'год', 2, 3, 4 => 'года', default => 'лет' };
        return 'Работаем уже '.$years.'+ '.$ending;
    }
}
