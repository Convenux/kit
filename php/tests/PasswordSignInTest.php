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

        $code = $this->signIn->code('ada@x.test');
        $this->assertNotNull($this->signIn->verify('ada@x.test', $code, 'secret-pass'));
        $this->assertNull($this->signIn->verify('ada@x.test', $code, 'other-pass'));
        $this->assertNotNull($this->signIn->attempt('ada@x.test', 'secret-pass'));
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
}
