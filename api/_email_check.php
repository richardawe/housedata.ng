<?php
/**
 * Small, free address checker used before any public form emails a
 * stranger-typed address: syntax, a disposable-domain list, then a DNS
 * check (MX, falling back to A/AAAA). No paid service.
 *
 * DNS errors count as "do not send" — a bot that types a junk domain
 * should cost us nothing, and a real visitor with a working inbox always
 * has resolvable mail DNS.
 */

/** Common throwaway-inbox domains. Deliberately small; extend as abuse shows up. */
const DISPOSABLE_EMAIL_DOMAINS = [
    '10minutemail.com', '10minutemail.net', '20minutemail.com', 'anonaddy.me',
    'burnermail.io', 'byom.de', 'dispostable.com', 'dropmail.me', 'emailondeck.com',
    'fakeinbox.com', 'getairmail.com', 'getnada.com', 'guerrillamail.biz',
    'guerrillamail.com', 'guerrillamail.de', 'guerrillamail.info', 'guerrillamail.net',
    'guerrillamail.org', 'guerrillamailblock.com', 'harakirimail.com', 'inboxkitten.com',
    'maildrop.cc', 'mailinator.com', 'mailinator.net', 'mailnesia.com', 'mailpoof.com',
    'mintemail.com', 'moakt.com', 'mohmal.com', 'mytemp.email', 'nada.email',
    'sharklasers.com', 'spam4.me', 'spamgourmet.com', 'temp-mail.io', 'temp-mail.org',
    'tempail.com', 'tempmail.com', 'tempmail.dev', 'tempmail.net', 'tempmailo.com',
    'tempr.email', 'throwawaymail.com', 'trashmail.com', 'trashmail.de', 'trashmail.net',
    'yopmail.com', 'yopmail.fr', 'yopmail.net',
];

/**
 * Returns 'ok', or a short reason code ('syntax', 'disposable', 'dns')
 * saying why the address must not be emailed. Callers must never show the
 * reason to the visitor — only the same neutral answer either way.
 *
 * $resolver, if given, replaces the real DNS lookup (tests only):
 * fn(string $domain): bool|null — true has mail DNS, false has none,
 * null lookup error.
 */
function email_address_check(string $email, ?callable $resolver = null): string {
    $email = trim($email);
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'syntax';
    }
    $at = strrpos($email, '@');
    $domain = strtolower(substr($email, $at + 1));
    // Require a dotted hostname; no IP literals or bare hosts.
    if ($domain === '' || $domain[0] === '[' || strpos($domain, '.') === false) {
        return 'syntax';
    }

    if (email_domain_is_disposable($domain)) {
        return 'disposable';
    }

    if ($resolver === null && isset($GLOBALS['hd_form_guard_hooks']['dns']) && is_callable($GLOBALS['hd_form_guard_hooks']['dns'])) {
        $resolver = $GLOBALS['hd_form_guard_hooks']['dns'];
    }
    $hasMailDns = $resolver ? $resolver($domain) : email_domain_has_mail_dns($domain);
    return $hasMailDns === true ? 'ok' : 'dns';
}

/** True if the domain, or any parent of it, is on the disposable list. */
function email_domain_is_disposable(string $domain): bool {
    $parts = explode('.', strtolower($domain));
    while (count($parts) >= 2) {
        if (in_array(implode('.', $parts), DISPOSABLE_EMAIL_DOMAINS, true)) return true;
        array_shift($parts);
    }
    return false;
}

/**
 * Real DNS check: true if the domain has a usable MX record (a "null MX"
 * of "." does not count), or failing any MX, an A/AAAA record. Returns
 * null on lookup error so the caller can treat errors as "do not send".
 */
function email_domain_has_mail_dns(string $domain): ?bool {
    $fqdn = rtrim($domain, '.') . '.';
    $mx = @dns_get_record($fqdn, DNS_MX);
    if ($mx === false) return null;
    if ($mx) {
        foreach ($mx as $record) {
            $target = rtrim((string) ($record['target'] ?? ''), '.');
            if ($target !== '') return true;
        }
        return false; // only a null MX: domain explicitly accepts no mail
    }
    $a = @dns_get_record($fqdn, DNS_A | DNS_AAAA);
    if ($a === false) return null;
    return count($a) > 0;
}
