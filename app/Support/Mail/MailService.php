<?php

namespace App\Support\Mail;

use App\Support\Monitoring\UrlCanonicalizer;
use Illuminate\Support\Facades\Cache;

/** Почтовая служба получателя по MX его домена: Яндекс, Mail.ru, REG.RU, … — она решает, принять письмо или отправить в спам. */
final class MailService
{
    public const OWN = 'own';         // свой сервер домена: у каждого свои правила, вместе не судим
    public const DEAD = 'dead';       // ни MX, ни сайта — почты нет
    public const UNKNOWN = 'unknown'; // DNS не ответил

    private const KNOWN = [
        'mail.ru' => 'mailru', 'yandex.ru' => 'yandex', 'yandex.net' => 'yandex', 'google.com' => 'google', 'googlemail.com' => 'google',
        'reg.ru' => 'regru', 'beget.com' => 'beget', 'beget.ru' => 'beget', 'timeweb.ru' => 'timeweb', 'outlook.com' => 'microsoft',
    ];

    public const LABELS = ['mailru' => 'Mail.ru', 'yandex' => 'Яндекс', 'google' => 'Google', 'regru' => 'REG.RU', 'beget' => 'Beget',
        'timeweb' => 'Timeweb', 'microsoft' => 'Microsoft', self::OWN => 'Свой сервер', self::DEAD => 'Почты нет', self::UNKNOWN => 'Не определена'];

    public static function label(string $service): string
    {
        return self::LABELS[$service] ?? $service;
    }

    /** Служба по адресу или домену. Кеш — неделя; DNS не ответил — час. */
    public static function of(string $emailOrDomain): string
    {
        $d = mb_strtolower(trim($emailOrDomain));
        $d = trim(str_contains($d, '@') ? (string) substr((string) strrchr($d, '@'), 1) : $d, " .\t>");
        if ($d === '') {
            return self::UNKNOWN;
        }
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $d)) {
            $d = idn_to_ascii($d) ?: $d;
        }
        $key = 'mailsvc:' . $d;
        $hit = Cache::get($key);
        if (is_string($hit)) {
            return $hit;
        }
        $s = self::resolve($d);
        Cache::put($key, $s, $s === self::UNKNOWN ? 3600 : 7 * 86400);

        return $s;
    }

    private static function resolve(string $domain): string
    {
        $mx = @dns_get_record($domain, DNS_MX);
        if ($mx === false) {
            return self::UNKNOWN;
        }
        if ($mx === []) {
            $a = @dns_get_record($domain, DNS_A);

            return $a === false ? self::UNKNOWN : ($a === [] ? self::DEAD : self::OWN);
        }
        usort($mx, fn ($x, $y) => ($x['pri'] ?? 0) <=> ($y['pri'] ?? 0));

        return self::fromMx($domain, (string) ($mx[0]['target'] ?? ''));
    }

    public static function fromMx(string $domain, string $mxHost): string
    {
        $mxHost = rtrim(mb_strtolower(trim($mxHost)), '.');
        if ($mxHost === '') {
            return self::DEAD; // «null MX» (RFC 7505): домен почту не принимает
        }
        $mx = UrlCanonicalizer::registrableDomain($mxHost);
        if (isset(self::KNOWN[$mx])) {
            return self::KNOWN[$mx];
        }

        return $mx === UrlCanonicalizer::registrableDomain($domain) ? self::OWN : $mx;
    }
}
