<?php
declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Tests\Catalog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\AppointBridge\Application\Catalog\CatalogException;
use SabbirTechLabs\AppointBridge\Application\Catalog\CatalogInput;

final class CatalogInputTest extends TestCase
{
    public function testAssignmentsNormalizeFullUnsignedIdsAndIgnoreInputOrder(): void
    {
        self::assertSame(
            ['active' => 1, 'service_ids' => ['18446744073709551615', '9']],
            CatalogInput::staff(['active' => true, 'service_ids' => [9, '18446744073709551615']])
        );
    }

    #[DataProvider('invalidCatalogFields')]
    public function testInvalidFieldsUseAStableError(string $operation, array $input): void
    {
        $this->expectException(CatalogException::class);
        $this->expectExceptionMessage('invalid_input');

        CatalogInput::$operation($input);
    }

    public static function invalidCatalogFields(): array
    {
        return [
            'duplicate service ID after normalization' => ['staff', ['service_ids' => [9, '9']]],
            'unrepresentable unsigned ID' => ['staff', ['service_ids' => ['18446744073709551616']]],
            'pseudo decimal ID' => ['staff', ['service_ids' => ['09']]],
            'coerced boolean' => ['staff', ['active' => 1]],
            'non-grid duration' => ['service', ['duration_minutes' => 29]],
            'invalid UTF-8' => ['service', ['name' => "\xFF"]],
            'unknown column' => ['service', ['id' => '42']],
            'invalid iso weekday' => ['weekly', [0 => []]],
            'overlapping working hours' => [
                'weekly',
                [1 => [
                    ['start_minute' => 540, 'end_minute' => 720],
                    ['start_minute' => 690, 'end_minute' => 780],
                ]],
            ],
            'arithmetic time zone' => ['policy', ['zone' => '+06:00']],
            'booking horizon beyond supported range' => ['policy', ['horizon_days' => 91]],
            'secret fields are outside policy allowlist' => ['policy', ['hmac_key' => 'notAKey']],
        ];
    }

    public function testWindowOrderingAndPolicyBoundaries(): void
    {
        $monday = ['start_minute' => 540, 'end_minute' => 720];
        $friday = ['start_minute' => 1020, 'end_minute' => 1440];

        self::assertSame([1 => [$monday], 5 => [$friday]], CatalogInput::weekly([5 => [$friday], 1 => [$monday]]));
        self::assertSame(
            ['zone' => 'Asia/Kathmandu', 'horizon_days' => 0, 'notice_minutes' => 1440],
            CatalogInput::policy(['zone' => 'Asia/Kathmandu', 'horizon_days' => 0, 'notice_minutes' => 1440])
        );
    }
}
