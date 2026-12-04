<?php

namespace Tests;

use Illuminate\Support\Facades\Cache;
use Modules\Promethee\Services\SimBriefApiSessionService;

final class SimBriefApiSessionServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_generation_state_is_short_lived_user_scoped_and_completable(): void
    {
        Cache::flush();

        /** @var SimBriefApiSessionService $sessions */
        $sessions = app(SimBriefApiSessionService::class);
        $session = $sessions->create(42, 'OP_TEST', 'FLIGHT_TEST', 'AIRCRAFT_TEST', 'AIRINTER_OP_TEST');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $session['state']);
        $this->assertSame('AIRINTER_OP_TEST', $session['static_id']);
        $this->assertNotNull($sessions->forUser($session['state'], 42));
        $this->assertNull($sessions->forUser($session['state'], 43));

        $this->assertTrue($sessions->complete($session['state'], 'OFP_12345'));
        $completed = $sessions->forUser($session['state'], 42);
        $this->assertSame('OFP_12345', $completed['ofp_id']);
        $this->assertNotNull($completed['completed_at']);

        $sessions->forget($session['state']);
        $this->assertNull($sessions->find($session['state']));
    }

    public function test_expected_ofp_cannot_be_replaced_by_callback(): void
    {
        $sessions = app(SimBriefApiSessionService::class);
        $session = $sessions->create(42, 'OP_TEST', 'FLIGHT_TEST', 'AIRCRAFT_TEST', 'STATIC_TEST', '1234567890_ABCD123456');
        $state = $session['state'];

        $this->assertFalse($sessions->complete($state, 'OTHER_OFP'));
        $this->assertSame('1234567890_ABCD123456', $sessions->find($state)['ofp_id']);
        $this->assertNull($sessions->find($state)['completed_at']);
        $this->assertTrue($sessions->complete($state, '1234567890_abcd123456'));
        $completed = $sessions->find($state);
        $this->assertSame('1234567890_ABCD123456', $completed['ofp_id']);
        $this->assertNotNull($completed['completed_at']);
        $this->assertFalse($sessions->complete($state, 'OTHER_OFP'));
        $this->assertTrue($sessions->complete($state, '1234567890_ABCD123456'));
        $this->assertSame($completed, $sessions->find($state));
        $sessions->forget($state);
        $this->assertFalse($sessions->complete($state, '1234567890_ABCD123456'));
    }

    public function test_session_lock_rejects_concurrent_access_and_releases_after_failure(): void
    {
        $sessions = app(SimBriefApiSessionService::class);
        $state = $sessions->create(42, 'OP_TEST', 'FLIGHT_TEST', 'AIRCRAFT_TEST', 'STATIC_TEST', 'OFP_12345')['state'];
        $sessions->withSessionLock($state, function () use ($sessions, $state) {
            try {
                $sessions->complete($state, 'OFP_12345');
                $this->fail('Concurrent callback must be rejected');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        });
        try {
            $sessions->withSessionLock($state, fn () => throw new \RuntimeException('test failure'));
            $this->fail('Expected failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('test failure', $exception->getMessage());
        }
        $this->assertTrue($sessions->complete($state, 'OFP_12345'));
    }
}
