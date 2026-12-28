<?php

namespace Tests\Unit;

use App\Http\RequireActiveAccount;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RequireActiveAccountTest extends TestCase
{
    public function test_guest_is_denied_without_querying_or_invoking_the_handler(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $request = Request::create('/synthetic-protected');
        $request->setUserResolver(fn (): null => null);
        $called = 0;

        try {
            (new RequireActiveAccount($connection))->handle($request, function () use (&$called): Response {
                $called++;

                return new Response;
            });
            $this->fail('Guest reached handler.');
        } catch (HttpException $exception) {
            $this->assertSame(401, $exception->getStatusCode());
        }

        $this->assertSame(0, $called);
    }

    public function test_current_state_overrides_a_stale_active_user_snapshot(): void
    {
        foreach (['pending', 'disabled', 'unknown', '', null] as $state) {
            $this->exerciseState($state, 403);
        }
    }

    public function test_current_active_state_allows_handler_without_granting_other_permissions(): void
    {
        $this->exerciseState('active', 200);
    }

    public function test_deleted_account_and_lookup_failure_do_not_reach_handler(): void
    {
        $this->exerciseState(null, 403, deleted: true);
        $this->exerciseState(null, 503, lookupFails: true);
    }

    private function exerciseState(?string $state, int $expectedStatus, bool $deleted = false, bool $lookupFails = false): void
    {
        $connection = $this->createMock(Connection::class);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->once())->method('table')->with('users')->willReturn($query);
        $query->expects($this->once())->method('useWritePdo')->willReturnSelf();
        $query->expects($this->once())->method('where')->with('id', 7)->willReturnSelf();

        if ($lookupFails) {
            $query->expects($this->once())->method('first')->willThrowException(new RuntimeException('Synthetic lookup failure.'));
        } else {
            $query->expects($this->once())->method('first')->with(['id', 'account_state'])
                ->willReturn($deleted ? null : (object) ['id' => 7, 'account_state' => $state]);
        }

        $user = new User;
        $user->setRawAttributes(['id' => 7, 'account_state' => 'active']);
        $request = Request::create('/synthetic-protected');
        $request->setUserResolver(fn (): User => $user);
        $called = 0;

        try {
            $response = (new RequireActiveAccount($connection))->handle($request, function () use (&$called): Response {
                $called++;

                return new Response('Synthetic protected response');
            });
            $this->assertSame(200, $expectedStatus);
            $this->assertSame('Synthetic protected response', $response->getContent());
        } catch (HttpException $exception) {
            $this->assertSame($expectedStatus, $exception->getStatusCode());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame($expectedStatus === 200 ? 1 : 0, $called);
    }
}
