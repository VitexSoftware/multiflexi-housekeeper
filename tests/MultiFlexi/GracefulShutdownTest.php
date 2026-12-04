<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://multiflexi.eu/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MultiFlexi\Test;

use MultiFlexi\Duty\AbstractDuty;
use MultiFlexi\Housekeeper;
use PHPUnit\Framework\TestCase;

/**
 * Offline tests of the graceful shutdown of the HouseKeeper cycle.
 */
class GracefulShutdownTest extends TestCase
{
    /**
     * @param AbstractDuty[] $duties
     */
    private function housekeeperWith(array $duties): Housekeeper
    {
        $reflection = new \ReflectionClass(Housekeeper::class);
        $housekeeper = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('duties')->setValue($housekeeper, $duties);

        return $housekeeper;
    }

    private function duty(string $name, \Closure $onPerform): AbstractDuty
    {
        return new class($name, $onPerform) extends AbstractDuty {
            public function __construct(string $name, private \Closure $onPerform)
            {
                parent::__construct();
                $this->name = $name;
            }

            public function perform(): array
            {
                ($this->onPerform)();

                return $this->result(1);
            }
        };
    }

    public function testAllDutiesRunWithoutShutdownRequest(): void
    {
        $ran = [];
        $housekeeper = $this->housekeeperWith([
            $this->duty('a', static function () use (&$ran): void { $ran[] = 'a'; }),
            $this->duty('b', static function () use (&$ran): void { $ran[] = 'b'; }),
        ]);

        $housekeeper->runAllDuties();

        $this->assertSame(['a', 'b'], $ran);
        $this->assertFalse($housekeeper->isShutdownRequested());
    }

    public function testDutyInProgressFinishesAndRemainingOnesAreNotStarted(): void
    {
        $ran = [];
        $housekeeper = $this->housekeeperWith([]);
        $reflection = new \ReflectionProperty(Housekeeper::class, 'duties');
        $reflection->setValue($housekeeper, [
            $this->duty('a', static function () use (&$ran): void { $ran[] = 'a'; }),
            // The signal arrives while duty "b" is running.
            $this->duty('b', static function () use (&$ran, $housekeeper): void {
                $housekeeper->requestShutdown();
                $ran[] = 'b';
            }),
            $this->duty('c', static function () use (&$ran): void { $ran[] = 'c'; }),
        ]);

        $housekeeper->runAllDuties();

        $this->assertSame(['a', 'b'], $ran, 'The running duty completes, the next one is not started');
        $this->assertTrue($housekeeper->isShutdownRequested());
    }

    public function testScriptInstallsSignalHandlersAndStopsLoop(): void
    {
        $source = file_get_contents(\dirname(__DIR__, 2).'/src/housekeeper.php');
        $this->assertStringContainsString('pcntl_signal(\SIGTERM', $source);
        $this->assertStringContainsString('requestShutdown()', $source);
        $this->assertStringContainsString('while ($daemonize && !$housekeeper->isShutdownRequested())', $source);
    }

    public function testUnitGivesRunningDutyTimeToFinish(): void
    {
        $unit = file_get_contents(\dirname(__DIR__, 2).'/debian/multiflexi-housekeeper.service');
        $this->assertMatchesRegularExpression('/^TimeoutStopSec=\d+/m', $unit);
    }
}
