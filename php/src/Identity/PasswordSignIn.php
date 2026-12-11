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

    /**
     * Why the last verify() returned null: `invalid_code` (wrong, $triesLeft more allowed),
     * `code_expired` (expired, used or never sent) or `code_spent` (all tries used). Null
     * after a success. None of them says whether the address has an account.
     */
    public private(set) ?string $refusal = null;

    /** With `invalid_code`: how many more tries this code takes. 0 otherwise. */
    public private(set) int $triesLeft = 0;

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

    /** With the right code: the account, created or given this password. Otherwise null, and $refusal says why. */
    public function verify(string $email, string $code, string $password, ?string $name = null): ?Model
    {
        $email = trim($email);
        $codeKey = $this->key('code', $email);
        $triesKey = $this->key('tries', $email);
        $this->refusal = null;
        $this->triesLeft = 0;
        $stored = $this->cache->get($codeKey);
        if ($stored === null) {
            // The try count outlives a spent code until the code would have expired.
            $this->refusal = $this->cache->get($triesKey, 0) >= self::MAX_TRIES ? 'code_spent' : 'code_expired';

            return null;
        }
        // Counted before comparing, atomically, so parallel guesses cannot pass the limit.
        $tries = $this->cache->increment($triesKey);
        if ($tries > self::MAX_TRIES || ! hash_equals($stored, hash('sha256', $code))) {
            if ($tries >= self::MAX_TRIES) {
                $this->cache->forget($codeKey);
                $this->refusal = 'code_spent';
            } else {
                $this->refusal = 'invalid_code';
                $this->triesLeft = self::MAX_TRIES - $tries;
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

    /**
     * Change a password with the current one. False when the account has no password, the
     * current one is wrong, or 10 wrong ones in 15 minutes locked this user out. On success:
     * the new hash, a new `remember_token` (sign the kept session in again for a cookie that
     * matches) and the user's web sessions deleted, all but $keepSession (a `sessions` id).
     * The caller checks the new password's rules first, and deletes API and push tokens.
     */
    public function change(Model $user, string $current, string $password, ?string $keepSession = null): bool
    {
        $failures = $this->key('change-failures', (string) $user->getKey());
        if ($this->cache->get($failures, 0) >= self::MAX_FAILURES) {
            return false;
        }
        $hash = $user->password;
        // As attempt(): one check either way, so having no password answers as slowly.
        if (! $this->hash->check($current, $hash ?? $this->dummy()) || $hash === null) {
            $this->count($failures, self::FAILURE_WINDOW);

            return false;
        }
        $this->cache->forget($failures);

        $hashed = $this->hash->make($password);
        $user->getConnection()->transaction(function () use ($user, $hashed, $keepSession): void {
            $user->forceFill(['password' => $hashed, 'remember_token' => Str::random(60)])->save();
            $user->getConnection()->table('sessions')->where('user_id', $user->getKey())
                ->when($keepSession !== null, fn ($q) => $q->where('id', '!=', $keepSession))->delete();
        });

        return true;
    }

    private function key(string $what, string $who): string
    {
        return "password-sign-in:{$what}:".hash('sha256', mb_strtolower($who));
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
