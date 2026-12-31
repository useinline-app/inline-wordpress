<?php
namespace Inline\WaitingRoom;

defined( 'ABSPATH' ) || exit;

// Counts and small signed notes are kept in the temporary folder of the server, not in this one, and need a lock.
// phpcs:disable WordPress.WP.AlternativeFunctions, PluginCheck.CodeAnalysis.WriteFile, WordPress.PHP.DevelopmentFunctions, WordPress.Security.EscapeOutput

/**
 * Inline guard for PHP: WordPress, Laravel and plain PHP. No dependencies, PHP 7.4+.
 *
 * Sends visitors without a pass to your waiting room, and lets the ones who have waited through.
 * A pass is checked right here with your room's secret, so visitors who were let in cost no extra call.
 * Call it before anything is sent to the visitor:
 *
 *   require 'inline-guard.php';
 *   InlineGuard::protect(['room' => '...', 'secret' => getenv('INLINE_SECRET'), 'match' => ['/checkout/*']]);
 *
 * Also: 'except' (paths to leave alone), 'whenDown' ('open' lets new visitors through when the waiting room
 * can't be reached, 'closed' holds them), and 'origin' (your public address, such as https://shop.example.com,
 * needed when a proxy changes the Host header).
 *
 * For a Shield, which covers a whole site, add 'shield' => true. Only pages wait, known bots don't, and each
 * visitor can open so many pages a minute. With 'address' (the visitor's IP address, such as
 * $_SERVER['HTTP_CF_CONNECTING_IP'] behind Cloudflare) it also limits each network.
 *
 * It also tells your waiting room every few seconds how fast your pages are, so people are let in at a pace your site
 * can take. That comes with Inline Plus.
 *
 * Keep the secret on your server. More: https://useinline.app/docs/snippets
 */
final class Guard
{
    private const QUEUE = 'https://queue.useinline.app';
    /** Seconds the room's state is reused, and seconds to wait for it. */
    private const FRESH = 5;
    /** With a Shield, the same for people who were let in. */
    private const CALM = 60;
    /** and the page for who opens too many */
    private const KEEP = 300;
    private const SLOW_DOWN = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>You opened a lot of pages</title><style>:root{color-scheme:light dark}body{font:17px/1.5 system-ui,sans-serif;display:grid;place-content:center;min-height:90vh;margin:0;padding:24px;text-align:center}</style><h1>You opened a lot of pages</h1><p>Wait a minute, and then load this page again.</p></html>';
    private const PATIENCE = 1.5;
    /** Seconds timings are added up before the room hears them, and seconds to wait for its answer. */
    private const TELL_AFTER = 5;
    private const HURRY = 0.5;
    /** With a Shield: how many times the pages of one visitor a network can open, and how much data a page can ask for. */
    private const NETWORK = 10;
    private const DATA = 20;

    /** Makes the calls to Inline when set, as function (string $url, float $seconds, ?string $body): string. Our WordPress plugin uses WordPress for them. */
    public static $call = null;

    public static function protect(array $options, ?array $server = null): void
    {
        $server = $server ?? $_SERVER;
        $answer = self::check($options, $server);
        if ($answer === null) {
            self::time($options, $server);
            return;
        }
        [$status, $headers, $body] = $answer;
        // With every header, because http_response_code() doesn't replace a status line that a framework has already set.
        foreach ($headers as $header) header($header, false, $status);
        echo $body;
        if (in_array('Retry-After: 60', $headers, true)) self::note($options, 429, 0);
        exit;
    }

    /** Times this page. Only protected pages count, and our own check is counted already. */
    private static function time(array $options, array $server): void
    {
        $path = preg_replace('~^/{2,}~', '/', explode('?', $server['REQUEST_URI'] ?? '/', 2)[0]);
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET' || ($server['HTTP_SEC_FETCH_MODE'] ?? 'navigate') !== 'navigate' || stripos($server['HTTP_ACCEPT'] ?? '', 'text/html') === false
            || strncmp($server['HTTP_USER_AGENT'] ?? '', 'Inline-Check/', 13) === 0 || !self::protects($path, $options['match'] ?? ['/*'], $options['except'] ?? [])) return;
        $from = $server['REQUEST_TIME_FLOAT'] ?? microtime(true);
        register_shutdown_function(static function () use ($options, $from) {
            $ms = (microtime(true) - $from) * 1000;
            // After everything else that waits for the end of the page.
            register_shutdown_function(static function () use ($options, $ms) {
                self::note($options, (int) http_response_code(), $ms);
            });
        });
    }

    /** Counts one answer in a small signed file, or a request that a Shield stopped (429), and tells the room every few seconds. */
    private static function note(array $options, int $status, float $ms): void
    {
        // Redirects and missing pages are quick and say little, and a refusal is about the visitor.
        if (!($status >= 500 || ($status >= 200 && $status < 300) || $status === 304 || $status === 429)) return;
        ['room' => $room, 'secret' => $secret] = $options;
        $queue = rtrim($options['queue'] ?? self::QUEUE, '/');
        $file = @fopen(sys_get_temp_dir() . '/inline-times-' . md5("$queue $room " . __FILE__), 'c+');
        // When another page is writing, this one doesn't wait: a few less don't matter.
        if (!$file || !flock($file, LOCK_EX | LOCK_NB)) return;
        [$known, $signature] = array_pad(explode('.', (string) stream_get_contents($file), 2), 2, '');
        $now = time();
        $all = hash_equals(hash_hmac('sha256', "times $known", $secret), $signature) ? json_decode($known, true) : null;
        // What is much older says nothing about now.
        if (!is_array($all) || $all['from'] < $now - 3 * self::TELL_AFTER) $all = ['from' => $now, 'quiet' => $all['quiet'] ?? 0, 'times' => [], 'failed' => 0, 'stopped' => $all['stopped'] ?? 0];
        $keep = static function (array $all) use ($file, $secret) {
            $known = json_encode($all);
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, $known . '.' . hash_hmac('sha256', "times $known", $secret));
            fflush($file);
        };
        if ($status === 429) $all['stopped']++;
        elseif ($all['quiet'] > $now) return;
        elseif ($status >= 500) $all['failed']++;
        else {
            // Steps on a scale where each is 10% longer than the one before.
            $step = (int) round(log(min(60000, max(1, $ms))) / log(1.1));
            $all['times'][$step] = ($all['times'][$step] ?? 0) + 1;
        }
        if ($now - $all['from'] < self::TELL_AFTER || $all['quiet'] > $now) {
            $keep($all);
            return;
        }
        // Without an answer it is quiet for a minute.
        $keep(['from' => $now, 'quiet' => $now + 60, 'times' => [], 'failed' => 0, 'stopped' => 0]);
        flock($file, LOCK_UN);
        // The visitor has the page before we go on, where PHP can do that.
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
        $base64 = static function (string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); };
        $said = $base64(json_encode(['s' => 'timings', 'i' => $room, 'at' => $now, 'times' => (object) $all['times'], 'failed' => $all['failed']] + ($all['stopped'] ? ['stopped' => $all['stopped']] : [])));
        $quiet = json_decode(self::call("$queue/r/$room/timings", self::HURRY, $said . '.' . $base64(hash_hmac('sha256', $said, $secret, true))), true)['quiet'] ?? null;
        if ($quiet !== null && flock($file, LOCK_EX | LOCK_NB)) $keep(['from' => time(), 'quiet' => time() + (int) $quiet, 'times' => [], 'failed' => 0, 'stopped' => 0]);
    }

    /** Asks Inline, or with a body tells it something. Empty when it didn't answer. */
    private static function call(string $url, float $seconds, ?string $body = null): string
    {
        if (self::$call) return (self::$call)($url, $seconds, $body);
        $context = stream_context_create(['http' => ['timeout' => $seconds, 'header' => "User-Agent: inline-guard-php\r\n" . ($body === null ? '' : "Content-Type: text/plain\r\n")] + ($body === null ? [] : ['method' => 'POST', 'content' => $body])]);
        return (string) @file_get_contents($url, false, $context);
    }

    /** What to send instead of the page, as [status, headers, body], or null to go on. */
    public static function check(array $options, array $server): ?array
    {
        $room = $options['room'] ?? '';
        $secret = $options['secret'] ?? '';
        if (!is_string($room) || !preg_match('/^[a-z0-9]{12}$/D', $room)) throw new \InvalidArgumentException('Inline: room is missing or wrong');
        if (!is_string($secret) || $secret === '') throw new \InvalidArgumentException('Inline: secret is missing');
        [$path, $query] = array_pad(explode('?', $server['REQUEST_URI'] ?? '/', 2), 2, '');
        $path = preg_replace('~^/{2,}~', '/', $path);
        if (!self::protects($path, $options['match'] ?? ['/*'], $options['except'] ?? [])) return null;

        $shield = !empty($options['shield']);
        $now = microtime(true);
        $cookie = "inl_$room";
        // An app sends its pass in a header, or 'none' when it doesn't have one yet.
        $app = $server['HTTP_X_INLINE_PASS'] ?? null;
        $held = self::read($secret, $room, $app, $now, $shield) ?? self::read($secret, $room, self::cookie($server['HTTP_COOKIE'] ?? '', $cookie), $now, $shield);
        $kept = [];
        $handed = null;
        foreach ($query === '' ? [] : explode('&', $query) as $field) {
            if (strncmp($field, 'inline_pass=', 12) === 0) $handed = $handed ?? urldecode(substr($field, 12));
            else $kept[] = $field;
        }
        $address = $path . ($kept ? '?' . implode('&', $kept) : '');
        if ($handed !== null) {
            // Back from the waiting room. The pass moves to a cookie, and out of the address so it isn't shared by accident.
            $pass = self::read($secret, $room, $handed, $now, $shield);
            $fresh = $pass && ($pass['h'] ?? 0) > $now;
            // Link previews and other programs may not keep a cookie, and would go round and round. Every browser sends Sec-Fetch-Mode.
            if ($shield && $fresh && !$held && !isset($server['HTTP_SEC_FETCH_MODE'])) $held = $pass;
            elseif ($fresh || $held) {
                $headers = ["Location: $address", 'Cache-Control: no-store'];
                if ($fresh) $headers[] = "Set-Cookie: $cookie=$handed; Path=/; Max-Age=" . (int) ($pass['exp'] - $now) . '; HttpOnly; Secure; SameSite=Lax';
                return [303, $headers, ''];
            }
        }
        $queue = rtrim($options['queue'] ?? self::QUEUE, '/');
        $closed = ($options['whenDown'] ?? 'open') === 'closed';
        if ($shield) {
            $kind = self::kind($server, $path);
            if ($kind === 'sent' || $kind === 'file') return null;
            [$wait, $pages] = self::mustWait($queue, $room, $secret, $closed, $held ? self::CALM : self::FRESH);
            if (!$wait || self::isKnownBot($queue, $room, $secret, $server['HTTP_USER_AGENT'] ?? '', $options['address'] ?? self::address($server))) return null;
            if ($held || $kind === 'data') {
                $limits = [];
                if ($held) $limits[] = ["$kind:" . $held['signed'], $kind === 'page' ? $pages : $pages * self::DATA];
                // Without a pass, what says that it is data can be a scraper after a page.
                if (!empty($options['address']) && ($kind === 'page' || !$held)) $limits[] = ['network:' . self::network($options['address']), $pages * self::NETWORK];
                if (!$pages || !self::isOver($limits, $queue, $room, $secret)) return null;
                return self::slowDown($kind === 'page', $queue, $room, $secret);
            }
        } elseif ($held || !self::mustWait($queue, $room, $secret, $closed)[0]) return null;

        $origin = rtrim($options['origin'] ?? 'https://' . ($server['HTTP_HOST'] ?? ''), '/');
        // Everyone comes by a Shield, so who doesn't have to wait goes straight back and sees no waiting room.
        $line = "$queue/r/$room" . ($shield ? '/go' : '') . '?return=' . rawurlencode($origin . $address);
        $mode = $server['HTTP_SEC_FETCH_MODE'] ?? 'navigate';
        // A script or an app can't show the waiting room, so it is told where it is.
        if ($app !== null || $mode !== 'navigate' || self::wantsData($server['HTTP_ACCEPT'] ?? '')) {
            return [429, ['Content-Type: application/json', 'Cache-Control: no-store'], json_encode(['error' => ['code' => 'queue', 'message' => 'Wait in line first', 'url' => $line]])];
        }
        return [303, ["Location: $line", 'Cache-Control: no-store'], ''];
    }

    /** The pass if it is genuine, for this room and not over, otherwise null. */
    private static function read(string $secret, string $room, ?string $token, float $now, bool $shield): ?array
    {
        $parts = $token !== null && strlen($token) < 1000 ? explode('.', $token) : [];
        if (count($parts) !== 2) return null;
        $signature = self::bytes($parts[1]);
        if ($signature === null || !hash_equals(hash_hmac('sha256', $parts[0], $secret, true), $signature)) return null;
        $pass = json_decode(self::bytes($parts[0]) ?? '', true);
        if (!is_array($pass) || ($pass['i'] ?? '') !== $room || ($pass['exp'] ?? 0) <= $now) return null;
        // While a Shield is off, it hands out short passes of another kind.
        $good = ($pass['s'] ?? '') === 'admitted' || ($shield && ($pass['s'] ?? '') === 'off' && ($pass['o'] ?? 0) > $now);
        return $good ? $pass + ['signed' => $parts[0]] : null;
    }

    /* ---------- Shield ---------- */

    /** What a request is for. Messages from other services and what pages load never wait at a Shield. */
    private static function kind(array $server, string $path): string
    {
        if (!in_array($server['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) || !empty($server['HTTP_UPGRADE'])) return 'sent';
        if (preg_match('/\.(avif|bmp|gif|ico|jpe?g|png|svg|webp|css|m?js|eot|otf|ttf|woff2?)$/iD', $path)) return 'file';
        $mode = $server['HTTP_SEC_FETCH_MODE'] ?? null;
        if ($mode) return $mode === 'navigate' ? 'page' : 'data';
        return preg_match('~html|\*/\*~i', $server['HTTP_ACCEPT'] ?? '*/*') ? 'page' : 'data';
    }

    /** Who is at the other end. A proxy next to this server adds that at the end of X-Forwarded-For, and visitors can only write what is before it. */
    private static function address(array $server): string
    {
        $near = $server['REMOTE_ADDR'] ?? '';
        if (filter_var($near, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $near;
        $all = explode(',', $server['HTTP_X_FORWARDED_FOR'] ?? '');
        return trim(end($all));
    }

    /** Many visitors can share a network: all of an IPv4 address, or the half of an IPv6 address that a provider gives out. */
    private static function network(string $address): string
    {
        $bytes = (string) @inet_pton($address);
        return strlen($bytes) === 16 ? bin2hex(substr($bytes, 0, 8)) : $address;
    }

    /** Anyone can say that they are Google, so Inline looks up whose address it is. The answers are kept in 256 small signed files. */
    private static function isKnownBot(string $queue, string $room, string $secret, string $agent, string $address): bool
    {
        if ($address === '' || !preg_match('/Google|bingbot|BingPreview|msnbot|adidxbot|Applebot|DuckDuckBot|Yandex|OAI-SearchBot|ChatGPT-User|Claude-(SearchBot|User)|PerplexityBot|Perplexity-User|DuckAssistBot|Pinterest|UptimeRobot/i', $agent)) return false;
        $file = sys_get_temp_dir() . '/inline-bot-' . md5("$queue $room " . __FILE__) . '-' . substr(md5($address), 0, 2);
        [$known, $signature] = array_pad(explode('.', (string) @file_get_contents($file), 2), 2, '');
        [$until, $answer] = array_pad(explode(' ', $known, 2), 2, '');
        if ((int) $until > time() && hash_equals(hash_hmac('sha256', "bot $address $known", $secret), $signature)) return $answer === 'yes';
        $is = json_decode(self::call("$queue/r/$room/bot?address=" . rawurlencode($address), self::PATIENCE), true)['bot'] ?? null;
        $known = time() + ($is === null ? 60 : 3600) . ($is ? ' yes' : ' no');
        @file_put_contents($file, $known . '.' . hash_hmac('sha256', "bot $address $known", $secret), LOCK_EX);
        return $is === true;
    }

    /**
     * Counts this minute's requests. Visitors are spread over 256 small files, which start over every minute. They aren't
     * signed: who can write there without us can only stop someone for a minute.
     */
    private static function isOver(array $limits, string $queue, string $room, string $secret): bool
    {
        $over = false;
        $minute = intdiv(time(), 60);
        foreach ($limits as [$key, $most]) {
            $key = substr(hash_hmac('sha256', "pages $queue $room $key", $secret), 0, 24);
            $file = @fopen(sys_get_temp_dir() . '/inline-pages-' . md5("$queue $room " . __FILE__) . '-' . substr($key, 0, 2), 'c+');
            if (!$file || !flock($file, LOCK_EX)) continue;
            $all = json_decode((string) stream_get_contents($file), true);
            if (!is_array($all) || ($all['minute'] ?? 0) !== $minute) $all = ['minute' => $minute];
            $times = $all[$key] = (int) ($all[$key] ?? 0) + 1;
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, json_encode($all));
            fclose($file);
            $over = $over || $times > $most;
        }
        return $over;
    }

    /**
     * What someone who opened too many pages sees. It has the look and the texts of the Shield, and a plain one takes its
     * place when Inline can't be reached. It is kept in a small signed file, like the state of the room.
     */
    private static function slowDown(bool $isPage, string $queue, string $room, string $secret): array
    {
        $headers = ['Cache-Control: no-store', 'Retry-After: 60'];
        if (!$isPage) return [429, array_merge(['Content-Type: application/json'], $headers), json_encode(['error' => ['code' => 'too_many', 'message' => 'Too many requests. Try again in a minute']])];
        $file = sys_get_temp_dir() . '/inline-limit-' . md5("$queue $room " . __FILE__);
        [$signature, $until, $page] = array_pad(explode(' ', (string) @file_get_contents($file), 3), 3, '');
        $genuine = hash_equals(hash_hmac('sha256', "limit $until $page", $secret), $signature);
        if (!$genuine) $page = self::SLOW_DOWN;
        if (!$genuine || (int) $until < time()) {
            $said = self::call("$queue/r/$room/limit", self::PATIENCE);
            if ($said === '') error_log("Inline: can't get the page of the Shield $room");
            else $page = $said;
            $until = time() + ($said === '' ? self::CALM : self::KEEP);
            @file_put_contents($file, hash_hmac('sha256', "limit $until $page", $secret) . " $until $page", LOCK_EX);
        }
        return [429, array_merge(['Content-Type: text/html; charset=utf-8'], $headers), $page];
    }

    /**
     * Whether the room makes people wait now, and of a Shield how many pages they can open. Turned off or unreachable, nobody has to wait.
     * PHP forgets everything between requests, so the answer is kept in a small file. It is signed,
     * because on shared hosting others can write there too.
     */
    private static function mustWait(string $queue, string $room, string $secret, bool $closed, int $fresh = self::FRESH): array
    {
        $file = sys_get_temp_dir() . '/inline-' . md5("$queue $room " . __FILE__ . ($closed ? ' closed' : ''));
        [$known, $signature] = array_pad(explode('.', (string) @file_get_contents($file), 2), 2, '');
        [$at, $answer, $pages] = array_pad(explode(' ', $known, 3), 3, '');
        $genuine = hash_equals(hash_hmac('sha256', "wait $known", $secret), $signature);
        if ($genuine && (int) $at > time() - $fresh) return [$answer !== 'no', (int) $pages];
        $pages = $genuine ? (int) $pages : 0;
        $wait = $closed;
        $said = json_decode(self::call("$queue/r/$room/status", self::PATIENCE), true);
        $status = $said['status'] ?? null;
        if ($status === null) error_log("Inline: can't reach the waiting room $room");
        else [$wait, $pages] = [$status !== 'draft' && $status !== 'ended', (int) ($said['pagesPerMin'] ?? 0)];
        $known = time() . ($wait ? ' yes ' : ' no ') . $pages;
        @file_put_contents($file, $known . '.' . hash_hmac('sha256', "wait $known", $secret), LOCK_EX);
        return [$wait, $pages];
    }

    /** Whether a path is one of `match` and not of `except`, whichever way it is written. */
    public static function protects(string $path, array $match, array $except): bool
    {
        [$plain, $worked] = self::spellings($path);
        return (self::matches($plain, $match) || self::matches($worked, $match)) && !(self::matches($plain, $except) && self::matches($worked, $except));
    }

    private static function matches(string $path, array $patterns): bool
    {
        foreach ($patterns as $text) {
            // '/checkout/*' covers /checkout, /checkout/ and everything below. '/checkout' covers the first two.
            $below = substr($text, -2) === '/*';
            $body = str_replace('\*', '.*', preg_quote(rtrim(self::spellings($below ? substr($text, 0, -2) : $text)[0], '/'), '~'));
            if (preg_match("~^$body" . ($below ? '(/.*)?' : '/?') . '$~sD', $path)) return true;
        }
        return false;
    }

    /**
     * One spelling for every way to write a path, so /Checkout, //checkout and /%63heckout are protected too.
     * Servers disagree about a hidden /../, so there is a second one with it worked out.
     */
    private static function spellings(string $path): array
    {
        $plain = strtolower(preg_replace('~[/\\\\]+~', '/', rawurldecode($path)));
        $parts = [];
        foreach (array_slice(explode('/', $plain), 1) as $part) {
            if ($part === '..') array_pop($parts);
            elseif ($part !== '.') $parts[] = $part;
        }
        return [$plain, '/' . implode('/', $parts)];
    }

    /** Asks for data and not for a page, the way apps do. Browsers always ask for text/html when they open a page. */
    private static function wantsData(string $accept): bool
    {
        return preg_match('/\bjson\b/i', $accept) && stripos($accept, 'text/html') === false;
    }

    private static function bytes(string $text): ?string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }

    private static function cookie(string $header, string $name): ?string
    {
        foreach (preg_split('/;\s*/', $header) as $c) if (strncmp($c, "$name=", strlen($name) + 1) === 0) return substr($c, strlen($name) + 1);
        return null;
    }
}
