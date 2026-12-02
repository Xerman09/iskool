<?php

namespace App\Support;

use Sqids\Sqids;

/**
 * Turns a primary key into something that is not a primary key to look at.
 *
 * /parent-fees/7 tells a visitor two things it never meant to: which row they
 * are reading, and that rows 1 through 6 exist. This replaces the number with a
 * short token - /parent-fees/qT4nKbY2 - and reads it back on the way in.
 *
 * What this is NOT
 * ----------------
 * It is not authorisation, and it is not a secret. Sqids is a reversible
 * encoding, and its own documentation says plainly not to rely on it for
 * sensitive data: an attacker who harvests enough tokens can recover the
 * alphabet and decode the rest. A token also outlives the page it appeared on,
 * through browser history, server logs and the Referer header.
 *
 * So this layer is worth exactly what it costs - a cleaner URL, and no free
 * census of how many students or invoices a school has. The question of who may
 * open a record is answered before this: see StudentAccessOnly and
 * OwnLeaveRequestOnly, which were written first for that reason.
 *
 * Why the alphabet is derived from APP_KEY
 * ----------------------------------------
 * Two deployments with different keys produce different tokens for the same id,
 * so a token lifted from one school's system means nothing in another's. It also
 * means tokens change if APP_KEY ever changes - which is already true of every
 * session, cookie and encrypted column in the application.
 */
class PublicId
{
    private const BASE     = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const MIN_LENGTH = 8;

    private static ?Sqids $sqids = null;

    public static function encode($id): string
    {
        return self::sqids()->encode([(int) $id]);
    }

    /**
     * Reads a token back, or returns null if it is not one we issued.
     *
     * Sqids can decode more than one string to the same number, so a decode is
     * only accepted when re-encoding reproduces the token exactly. Without that
     * check a caller could offer any of several spellings of the same id, and
     * logs would disagree with each other about what was asked for.
     */
    public static function decode(string $token): ?int
    {
        if ($token === '' || strlen($token) < self::MIN_LENGTH) {
            return null;
        }

        $numbers = self::sqids()->decode($token);

        if (count($numbers) !== 1 || $numbers[0] < 0) {
            return null;
        }

        return self::encode($numbers[0]) === $token ? (int) $numbers[0] : null;
    }

    /**
     * Whether a route segment is already a plain key rather than a token.
     *
     * Rollout is route by route, and a link printed before a route was converted
     * may still be in somebody's tab. Recognising both lets a converted route
     * keep answering the old URL instead of 404ing a parent mid-session.
     */
    public static function looksLikeKey($value): bool
    {
        return is_numeric($value) && (string) (int) $value === (string) $value;
    }

    private static function sqids(): Sqids
    {
        return self::$sqids ??= new Sqids(
            alphabet: self::alphabet(),
            minLength: self::MIN_LENGTH,
            blocklist: []            /* deliberate: an empty blocklist keeps encode
                                        deterministic and costs nothing to check */
        );
    }

    /**
     * The base alphabet, shuffled into an order that only this APP_KEY produces.
     */
    private static function alphabet(): string
    {
        $letters = str_split(self::BASE);
        $stream  = hash('sha256', 'iskoolify.public-id|' . config('app.key'), true);

        /* Fisher-Yates, with the swap positions taken from the key's digest
           rather than from rand() - so every boot of every process on this
           deployment shuffles to the same order. */
        for ($i = count($letters) - 1; $i > 0; $i--) {
            $byte = ord($stream[$i % strlen($stream)]) ^ ord($stream[($i * 7 + 3) % strlen($stream)]);
            $j    = $byte % ($i + 1);

            [$letters[$i], $letters[$j]] = [$letters[$j], $letters[$i]];
        }

        return implode('', $letters);
    }
}
