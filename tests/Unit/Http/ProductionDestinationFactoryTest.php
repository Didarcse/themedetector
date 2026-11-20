<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Modules\Http\Curl\CurlPinning;
use App\Modules\Http\Curl\NativeCurlAdapter;
use App\Modules\Http\CurlFactory;
use App\Modules\Http\CurlHttpClient;
use App\Modules\Http\HttpClient;
use App\Modules\Http\ProductionDestinationFactory;
use App\Modules\Http\ResolvedDestination;
use App\Modules\Http\UrlHostPolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Architecture tests for the production destination-construction boundary.
 */
final class ProductionDestinationFactoryTest extends TestCase
{
    public function test_factory_is_final_and_cannot_be_instantiated(): void
    {
        $class = new ReflectionClass(ProductionDestinationFactory::class);

        self::assertTrue($class->isFinal());

        $constructor = $class->getConstructor();

        self::assertInstanceOf(ReflectionMethod::class, $constructor);
        self::assertTrue($constructor->isPrivate());
    }

    public function test_create_has_only_fixed_destination_parameters(): void
    {
        $method = new ReflectionMethod(ProductionDestinationFactory::class, 'create');
        $parameters = $method->getParameters();

        self::assertCount(4, $parameters);
        self::assertSame(
            ['host', 'port', 'addresses', 'ipLiteral'],
            array_map(static fn ($parameter): string => $parameter->getName(), $parameters),
        );

        foreach ($parameters as $parameter) {
            self::assertFalse($parameter->isOptional());
        }

        $this->assertNoValidatorParameter(ProductionDestinationFactory::class, 'create');
    }

    public function test_production_apis_have_no_address_validator_parameters(): void
    {
        $apis = [
            [ResolvedDestination::class, 'fromProductionPolicy'],
            [CurlPinning::class, 'assertPublicAddresses'],
            [NativeCurlAdapter::class, '__construct'],
            [CurlFactory::class, 'create'],
            [CurlHttpClient::class, '__construct'],
            [HttpClient::class, '__construct'],
            [UrlHostPolicy::class, '__construct'],
        ];

        foreach ($apis as [$class, $method]) {
            $this->assertNoValidatorParameter($class, $method);
        }
    }

    /**
     * @param class-string $class
     */
    private function assertNoValidatorParameter(string $class, string $method): void
    {
        $reflection = new ReflectionMethod($class, $method);

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();

            self::assertStringNotContainsString(
                'AddressValidator',
                $type === null ? '' : (string) $type,
                $class . '::' . $method . ' must not accept an arbitrary validator.',
            );
        }
    }
}
