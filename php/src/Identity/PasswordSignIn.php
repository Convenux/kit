<?php

declare(strict_types=1);

namespace Convenux\Kit\Identity;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Email and password, next to the providers. Nothing touches `users` before the emailed code
 * is right: Resolver joins a provider sign-in to the account with the same verified address,
 * so an account or password set on an unproven address would hand that account away.
 */
final class PasswordSignIn
{
    private const int MAX_FAILURES = 10;

    private const int FAILURE_WINDOW = 15 * 60;

    private const int MAX_CODES = 5;

    private const int MAX_TRIES = 5;

    private const int CODE_LIFETIME = 15 * 60;

    public function __construct(private Cache $cache, private Hasher $hash) {}

    /** The account this email and password sign in to, or null. */
    public function attempt(string $email, string $password): ?Model
    {
        $email = trim($email);
        // Per address, not per IP: all of the website's requests come from one server.
        $failures = $this->key('failures', $email);
        if ($this->cache->get($failures, 0) >= self::MAX_FAILURES) {
            return null;
        }

        $user = Resolver::userModel()::query()->email($email)->first();
        $hash = $user?->password;
        // Always one check, so an unknown address or one without a password answers as slowly.
        if (! $this->hash->check($password, $hash ?? $this->dummy()) || $hash === null) {
            $this->count($failures, self::FAILURE_WINDOW);

            return null;
        }
        $this->cache->forget($failures);

        return $user;
    }

    /** A new 6-digit code for this email, for the app to mail; null when over the hourly limit. */
    public function code(string $email): ?string
    {
        $email = trim($email);
        if ($this->count($this->key('codes', $email), 3600) > self::MAX_CODES) {
            return null;
        }

        // Whether or not an account exists: the caller answers the same either way.
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $this->cache->put($this->key('code', $email), hash('sha256', $code), self::CODE_LIFETIME);
        $this->cache->put($this->key('tries', $email), 0, self::CODE_LIFETIME);

        return $code;
    }

    /** With the right code: the account, created or given this password. Otherwise null. */
    public function verify(string $email, string $code, string $password, ?string $name = null): ?Model
    {
        $email = trim($email);
        $codeKey = $this->key('code', $email);
        $triesKey = $this->key('tries', $email);
        $stored = $this->cache->get($codeKey);
        if ($stored === null) {
            return null;
        }
        // Counted before comparing, atomically, so parallel guesses cannot pass the limit.
        $tries = $this->cache->increment($triesKey);
        if ($tries > self::MAX_TRIES || ! hash_equals($stored, hash('sha256', $code))) {
            if ($tries >= self::MAX_TRIES) {
                $this->cache->forget($codeKey);
            }

            return null;
        }
        // ponytail: get-then-forget, so two requests with the right code at the same instant both pass; an atomic pull needs a lock-capable store
        $this->cache->forget($codeKey);
        $this->cache->forget($triesKey);

        $users = Resolver::userModel();
        $db = (new $users)->getConnection();
        $hashed = $this->hash->make($password);

        return $db->transaction(function () use ($db, $users, $email, $name, $hashed): Model {
            // ponytail: two first verifications of one address at once: the second fails on the unique lower(email) index
            $user = $users::query()->email($email)->first() ?? (new $users)->forceFill(['name' => $name, 'email' => $email]);
            $user->forceFill([
                'password' => $hashed,
                // The code proved the inbox.
                'email_verified_at' => $user->email_verified_at ?? Carbon::now(),
                'remember_token' => Str::random(60),
            ])->save();
            // A new password ends every web session elsewhere.
            $db->table('sessions')->where('user_id', $user->getKey())->delete();

            return $user;
        });
    }

    private function key(string $what, string $email): string
    {
        return "password-sign-in:{$what}:".hash('sha256', mb_strtolower($email));
    }

    /** One more in a window that starts at the first. */
    private function count(string $key, int $seconds): int
    {
        $this->cache->add($key, 0, $seconds);

        return (int) $this->cache->increment($key);
    }

    /** Made by the app's own hasher, so it costs what a real check costs. */
    private function dummy(): string
    {
        return $this->cache->rememberForever('password-sign-in:dummy', fn (): string => $this->hash->make(Str::random(40)));
    }
}
