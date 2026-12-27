<?php

namespace App\Tickets;

use Closure;

/**
 * Checks the DKIM signature of an email (RFC 6376 and 8463). The address an email says it is from
 * can be made up by anyone. A valid signature of the address's own domain proves that the domain's
 * mail server sent it, and that the text and the sender were not changed on the way.
 *
 * This is stricter than the standard asks: SHA-1, keys under 1024 bits, signatures over only part
 * of the text, and keys that are still being tested do not count.
 */
class DkimVerifier
{
    private const MAX_SIGNATURES = 5;

    /**
     * Looks up the TXT records of a name. Tests replace it, since made-up names do not resolve.
     *
     * @var (Closure(string): list<string>)|null
     */
    public static ?Closure $resolveUsing = null;

    /**
     * A valid signature by the domain of $address (or a domain above it), or null when there is none.
     */
    public function signature(string $email, string $address): ?string
    {
        $domain = strtolower(substr((string) strrchr($address, '@'), 1));
        $email = (string) preg_replace('/(?<!\r)\n/', "\r\n", $email);
        [$head, $body] = array_pad(explode("\r\n\r\n", $email, 2), 2, '');
        $headers = self::headers($head);

        // With two senders, the one that was signed may not be the one that is shown.
        if ($domain === '' || count(array_filter($headers, fn (array $header): bool => $header[0] === 'from')) !== 1) {
            return null;
        }

        $signatures = array_filter($headers, fn (array $header): bool => $header[0] === 'dkim-signature');

        foreach (array_slice($signatures, 0, self::MAX_SIGNATURES, true) as $position => [, $field]) {
            $others = $headers;
            unset($others[$position]);

            if ($this->isValid($field, array_values($others), $body, $domain)) {
                return self::tags(self::value($field))['b'];
            }
        }

        return null;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $headers  The other header fields, in order.
     */
    private function isValid(string $field, array $headers, string $body, string $domain): bool
    {
        $tags = self::tags(self::value($field));
        $signer = strtolower($tags['d'] ?? '');
        $selector = strtolower($tags['s'] ?? '');
        $name = '/^(?=.{1,253}$)[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/D';
        $signed = array_map('trim', explode(':', strtolower($tags['h'] ?? '')));
        [$headerStyle, $bodyStyle] = array_pad(explode('/', strtolower($tags['c'] ?? 'simple/simple'), 2), 2, 'simple');

        if (
            ($tags['v'] ?? '') !== '1'
            || ! in_array($tags['a'] ?? '', ['rsa-sha256', 'ed25519-sha256'], true)
            || preg_match($name, $signer) !== 1 || ! str_contains($signer, '.') || preg_match($name, $selector) !== 1
            || ($signer !== $domain && ! str_ends_with($domain, '.'.$signer))
            || ! in_array('from', $signed, true) || count($signed) > 100
            // "l" signs only the start of the text, so anything could be added below it.
            || isset($tags['l'])
            || (isset($tags['x']) && (! ctype_digit($tags['x']) || (int) $tags['x'] < now()->getTimestamp()))
            || ! in_array($headerStyle, ['simple', 'relaxed'], true) || ! in_array($bodyStyle, ['simple', 'relaxed'], true)
        ) {
            return false;
        }

        $signature = base64_decode($tags['b'] ?? '', true);
        $bodyHash = base64_decode($tags['bh'] ?? '', true);

        if (! is_string($signature) || $signature === '' || ! is_string($bodyHash) || ! hash_equals(hash('sha256', self::body($body, $bodyStyle), true), $bodyHash)) {
            return false;
        }

        // Each name takes the last header field not used yet. A name without one signs that there is none.
        $data = '';

        foreach ($signed as $wanted) {
            for ($index = count($headers) - 1; $index >= 0; $index--) {
                if ($headers[$index][0] === $wanted) {
                    $data .= self::header($headers[$index][1], $headerStyle)."\r\n";
                    array_splice($headers, $index, 1);

                    break;
                }
            }
        }

        // The signature signs itself too, with an empty "b".
        $colon = (int) strpos($field, ':');
        $empty = substr($field, 0, $colon + 1).preg_replace('/((?:^|;)\s*b\s*=)[^;]*/', '$1', substr($field, $colon + 1), 1);
        $data .= self::header($empty, $headerStyle);

        return $this->matchesKey($selector.'._domainkey.'.$signer, $tags['a'], $data, $signature);
    }

    private function matchesKey(string $name, string $algorithm, string $data, string $signature): bool
    {
        $type = strstr($algorithm, '-', true);

        foreach (array_slice($this->records($name), 0, 5) as $record) {
            $key = self::tags($record);
            $bytes = base64_decode($key['p'] ?? '', true);

            if (
                ($key['v'] ?? 'DKIM1') !== 'DKIM1' || ($key['k'] ?? 'rsa') !== $type
                || ! is_string($bytes) || $bytes === ''
                || (isset($key['h']) && ! in_array('sha256', array_map('trim', explode(':', strtolower($key['h']))), true))
                || in_array('y', array_map('trim', explode(':', strtolower($key['t'] ?? ''))), true)
            ) {
                continue;
            }

            if ($type === 'ed25519') {
                if (strlen($bytes) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                    && sodium_crypto_sign_verify_detached($signature, hash('sha256', $data, true), $bytes)) {
                    return true;
                }

                continue;
            }

            $public = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($bytes), 64, "\n")."-----END PUBLIC KEY-----\n");
            $details = $public === false ? false : openssl_pkey_get_details($public);

            if ($public !== false && $details !== false && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 1024
                && openssl_verify($data, $signature, $public, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function records(string $name): array
    {
        if (self::$resolveUsing !== null) {
            return (self::$resolveUsing)($name);
        }

        // A name server that does not answer gets a second try.
        $records = @dns_get_record($name, DNS_TXT) ?: @dns_get_record($name, DNS_TXT);

        return array_values(array_filter(array_map(fn (array $record): string => (string) ($record['txt'] ?? ''), $records ?: [])));
    }

    /**
     * The header fields in order, each as [lower-case name, field with its line breaks].
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function headers(string $head): array
    {
        $fields = [];

        foreach (preg_split('/\r\n(?![ \t])/', $head) ?: [] as $field) {
            $colon = strpos($field, ':');

            if ($colon !== false) {
                $fields[] = [strtolower(trim(substr($field, 0, $colon))), $field];
            }
        }

        return $fields;
    }

    private static function value(string $field): string
    {
        return substr($field, (int) strpos($field, ':') + 1);
    }

    /**
     * @return array<string, string>
     */
    private static function tags(string $list): array
    {
        $tags = [];

        foreach (explode(';', $list) as $tag) {
            [$name, $value] = array_pad(explode('=', $tag, 2), 2, null);
            $name = trim((string) $name);

            if ($value !== null && $name !== '') {
                // A tag given twice makes the whole list invalid.
                if (isset($tags[$name])) {
                    return [];
                }

                $tags[$name] = (string) preg_replace('/\s+/', '', $value);
            }
        }

        return $tags;
    }

    private static function header(string $field, string $style): string
    {
        if ($style === 'simple') {
            return $field;
        }

        $colon = (int) strpos($field, ':');
        $value = (string) preg_replace('/[ \t]+/', ' ', str_replace("\r\n", '', substr($field, $colon + 1)));

        return strtolower(rtrim(substr($field, 0, $colon))).':'.trim($value, " \t");
    }

    private static function body(string $body, string $style): string
    {
        if ($style === 'relaxed') {
            $body = (string) preg_replace('/[ \t]+/', ' ', $body);
            $body = str_replace(" \r\n", "\r\n", $body);
            $body = str_ends_with($body, ' ') ? substr($body, 0, -1) : $body;
        }

        // Empty lines at the end do not count.
        $length = strlen($body);

        while ($length >= 2 && $body[$length - 1] === "\n" && $body[$length - 2] === "\r") {
            $length -= 2;
        }

        $body = substr($body, 0, $length);

        return $style === 'relaxed' && $body === '' ? '' : $body."\r\n";
    }
}
