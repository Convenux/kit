<?php

declare(strict_types=1);

namespace Convenux\Kit\Tests;

use Convenux\Kit\Identity\IsAccount;
use Convenux\Kit\Identity\PasswordSignIn;
use Convenux\Kit\Identity\Resolver;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class PasswordAccount extends Model
{
    use IsAccount;

    protected $table = 'users';
}

final class PasswordSignInTest extends TestCase
{
    private Manager $db;

    private PasswordSignIn $signIn;

    protected function setUp(): void
    {
        $this->db = new Manager;
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $schema = $this->db->schema();
        $schema->create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable()->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password')->nullable();
            $t->string('remember_token')->nullable();
            $t->string('avatar_url')->nullable();
            $t->boolean('avatar_custom')->default(false);
            $t->timestamps();
        });
        $schema->create('social_accounts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id');
            $t->string('provider');
            $t->string('provider_user_id');
            $t->string('handle')->nullable();
            $t->timestamps();
        });
        $schema->create('sessions', function (Blueprint $t): void {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable();
        });
        Resolver::$userModel = PasswordAccount::class;
        $this->signIn = new PasswordSignIn(new Repository(new ArrayStore), new BcryptHasher(['rounds' => 4]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function test_the_right_code_makes_a_verified_account_that_then_signs_in(): void
    {
        $code = $this->signIn->code(' Ada@x.test ');
        $user = $this->signIn->verify('ada@x.test', $code, 'secret-pass', 'Ada');

        $this->assertNotNull($user);
        $this->assertSame('Ada', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame($user->id, $this->signIn->attempt('ADA@x.test', 'secret-pass')?->id);
        $this->assertNull($this->signIn->attempt('ada@x.test', 'wrong'));
        $this->assertNull($this->signIn->attempt('bob@x.test', 'secret-pass'));
    }

    public function test_a_wrong_code_counts_and_five_of_them_burn_the_code(): void
    {
        $code = $this->signIn->code('ada@x.test');
        $wrong = $code === '000000' ? '000001' : '000000';

        $this->assertNull($this->signIn->verify('ada@x.test', $wrong, 'secret-pass'));
        $this->assertNotNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));

        $code = $this->signIn->code('ada@x.test');
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->signIn->verify('ada@x.test', $wrong, 'other-pass'));
        }
        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'other-pass'));
        $this->assertNotNull($this->signIn->attempt('ada@x.test', 'secret-pass'));
    }

    public function test_a_code_expires_and_is_used_once(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $code = $this->signIn->code('ada@x.test');
        Carbon::setTestNow('2026-01-01 12:15:01');
        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));
        $this->assertSame('code_expired', $this->signIn->refusal);

        $code = $this->signIn->code('ada@x.test');
        $this->assertNotNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));
        $this->assertNull($this->signIn->refusal);
        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'other-pass'));
        $this->assertSame('code_expired', $this->signIn->refusal);
        $this->assertNotNull($this->signIn->attempt('ada@x.test', 'secret-pass'));

        $this->assertNull($this->signIn->verify('bob@x.test', '123456', 'secret-pass'));
        $this->assertSame('code_expired', $this->signIn->refusal);
    }

    public function test_a_refusal_says_why_and_counts_the_tries_down_to_spent(): void
    {
        $code = $this->signIn->code('ada@x.test');
        $wrong = $code === '000000' ? '000001' : '000000';

        $seen = [];
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->signIn->verify('ada@x.test', $wrong, 'secret-pass'));
            $seen[] = [$this->signIn->refusal, $this->signIn->triesLeft];
        }
        $this->assertSame([['invalid_code', 4], ['invalid_code', 3], ['invalid_code', 2], ['invalid_code', 1], ['code_spent', 0]], $seen);

        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));
        $this->assertSame(['code_spent', 0], [$this->signIn->refusal, $this->signIn->triesLeft]);

        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));
        $this->assertSame('code_expired', $this->signIn->refusal);
    }

    public function test_the_refusals_do_not_tell_whether_the_address_has_an_account(): void
    {
        $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass');

        $answers = [];
        foreach (['ada@x.test', 'bob@x.test'] as $email) {
            $this->signIn->verify($email, '123456', 'secret-pass');
            $answers[$email][] = $this->signIn->refusal;
            $code = $this->signIn->code($email);
            $wrong = $code === '000000' ? '000001' : '000000';
            for ($i = 0; $i < 6; $i++) {
                $this->signIn->verify($email, $wrong, 'other-pass');
                $answers[$email][] = [$this->signIn->refusal, $this->signIn->triesLeft];
            }
        }

        $this->assertSame($answers['ada@x.test'], $answers['bob@x.test']);
    }

    public function test_verifying_a_provider_only_account_keeps_it_and_ends_its_sessions(): void
    {
        $ada = Resolver::resolve('google', 'g1', 'ada@x.test', 'Ada', null, null);
        $ada->forceFill(['remember_token' => 'old'])->save();
        $this->db->table('sessions')->insert([['id' => 's1', 'user_id' => $ada->id], ['id' => 's2', 'user_id' => null]]);
        $this->assertNull($this->signIn->attempt('ada@x.test', ''));

        $user = $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass', 'Someone Else');

        $this->assertSame($ada->id, $user->id);
        $this->assertSame('Ada', $user->fresh()->name);
        $this->assertNotSame('old', $user->fresh()->remember_token);
        $this->assertSame(['s2'], $this->db->table('sessions')->pluck('id')->all());
        $this->assertSame($ada->id, $this->signIn->attempt('ada@x.test', 'secret-pass')?->id);
    }

    public function test_a_provider_with_the_same_verified_address_joins_the_password_account(): void
    {
        $user = $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass');

        $this->assertSame($user->id, Resolver::resolve('google', 'g1', 'Ada@X.test', 'Ada', null, null)->id);
    }

    public function test_at_most_five_codes_an_hour(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotNull($this->signIn->code('ada@x.test'));
        }
        $this->assertNull($this->signIn->code('ADA@x.test'));
        $this->assertNotNull($this->signIn->code('bob@x.test'));

        Carbon::setTestNow('2026-01-01 13:00:01');
        $this->assertNotNull($this->signIn->code('ada@x.test'));
    }

    public function test_ten_wrong_passwords_lock_the_address_for_fifteen_minutes(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass');
        for ($i = 0; $i < 10; $i++) {
            $this->assertNull($this->signIn->attempt('ada@x.test', 'wrong'));
        }
        $this->assertNull($this->signIn->attempt('ada@x.test', 'secret-pass'));

        Carbon::setTestNow('2026-01-01 12:15:01');
        $this->assertNotNull($this->signIn->attempt('ada@x.test', 'secret-pass'));
    }

    public function test_change_needs_the_current_password_and_ends_the_other_sessions(): void
    {
        $ada = $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass');
        $ada->forceFill(['remember_token' => 'old'])->save();
        $this->db->table('sessions')->insert([
            ['id' => 'here', 'user_id' => $ada->id], ['id' => 'there', 'user_id' => $ada->id], ['id' => 'bob', 'user_id' => $ada->id + 1],
        ]);

        $this->assertFalse($this->signIn->change($ada, 'wrong', 'new-pass', 'here'));
        $this->assertSame('old', $ada->fresh()->remember_token);
        $this->assertCount(3, $this->db->table('sessions')->get());

        $this->assertTrue($this->signIn->change($ada, 'secret-pass', 'new-pass', 'here'));
        $this->assertNotSame('old', $ada->fresh()->remember_token);
        $this->assertSame(['bob', 'here'], $this->db->table('sessions')->orderBy('id')->pluck('id')->all());
        $this->assertNull($this->signIn->attempt('ada@x.test', 'secret-pass'));
        $this->assertSame($ada->id, $this->signIn->attempt('ada@x.test', 'new-pass')?->id);

        $this->assertTrue($this->signIn->change($ada, 'new-pass', 'newer-pass'));
        $this->assertSame(['bob'], $this->db->table('sessions')->pluck('id')->all());
    }

    public function test_change_refuses_an_account_without_a_password(): void
    {
        $ada = Resolver::resolve('google', 'g1', 'ada@x.test', 'Ada', null, null);

        $this->assertFalse($this->signIn->change($ada, '', 'new-pass'));
        $this->assertFalse($this->signIn->change($ada, 'anything', 'new-pass'));
        $this->assertNull($ada->fresh()->password);
    }

    public function test_ten_wrong_current_passwords_lock_change_for_fifteen_minutes(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $ada = $this->signIn->verify('ada@x.test', $this->signIn->code('ada@x.test'), 'secret-pass');
        for ($i = 0; $i < 10; $i++) {
            $this->assertFalse($this->signIn->change($ada, 'wrong', 'new-pass'));
        }
        $this->assertFalse($this->signIn->change($ada, 'secret-pass', 'new-pass'));
        $this->assertNotNull($this->signIn->attempt('ada@x.test', 'secret-pass'));

        Carbon::setTestNow('2026-01-01 12:15:01');
        $this->assertTrue($this->signIn->change($ada, 'secret-pass', 'new-pass'));
    }
}
