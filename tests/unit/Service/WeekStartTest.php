<?php

declare(strict_types=1);

namespace Service;

use OCA\Tickbuddy\Service\WeekStart;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

final class WeekStartTest extends TestCase {
	/**
	 * @param array<string, string> $core The user's `core` values
	 * @param array<string, int> $firstDays Locale => its first day
	 */
	private static function weekStart(TestCase $test, array $core, array $firstDays = ['en_US' => 0, 'de_DE' => 1]): WeekStart {
		$config = $test->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(function (string $user, string $app, string $key, string $default = '') use ($test, $core): string {
			$test->assertSame('core', $app);
			return $core[$key] ?? $default;
		});
		$factory = $test->createMock(IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null, ?string $locale = null) use ($test, $firstDays): IL10N {
			$test->assertSame('lib', $app);
			$l = $test->createMock(IL10N::class);
			$l->method('l')->willReturnCallback(fn (string $type) => $type === 'firstday' ? $firstDays[$locale ?? 'en_US'] : false);
			return $l;
		});
		return new WeekStart($config, $factory);
	}

	public function testTheUsersSettingWins(): void {
		$this->assertSame(6, self::weekStart($this, ['first_day_of_week' => '6', 'locale' => 'de_DE'])->forUser('u'));
		$this->assertSame(0, self::weekStart($this, ['first_day_of_week' => '0', 'locale' => 'de_DE'])->forUser('u'));
	}

	public function testWithoutASettingTheLocalesFirstDay(): void {
		$this->assertSame(0, self::weekStart($this, ['locale' => 'en_US'])->forUser('u'));
		$this->assertSame(1, self::weekStart($this, ['locale' => 'de_DE'])->forUser('u'));
	}

	public function testAnUnreadableSettingFallsBackToTheLocale(): void {
		$this->assertSame(1, self::weekStart($this, ['first_day_of_week' => '7', 'locale' => 'de_DE'])->forUser('u'));
	}

	public function testNoLocaleAsksForNextcloudsOwn(): void {
		$this->assertSame(0, self::weekStart($this, [])->forUser('u'));
	}
}
