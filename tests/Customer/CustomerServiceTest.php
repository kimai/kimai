<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Customer;

use App\Configuration\SystemConfiguration;
use App\Customer\CustomerService;
use App\Entity\Customer;
use App\Event\CustomerCreateEvent;
use App\Event\CustomerCreatePostEvent;
use App\Event\CustomerCreatePreEvent;
use App\Event\CustomerMetaDefinitionEvent;
use App\Event\CustomerUpdatePostEvent;
use App\Event\CustomerUpdatePreEvent;
use App\Repository\CustomerRepository;
use App\Tests\Mocks\SystemConfigurationFactory;
use App\Validator\ValidationFailedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[CoversClass(CustomerService::class)]
class CustomerServiceTest extends TestCase
{
    private function getSut(
        ?EventDispatcherInterface $dispatcher = null,
        ?ValidatorInterface $validator = null,
        ?SystemConfiguration $configuration = null
    ): CustomerService {
        $repository = $this->createMock(CustomerRepository::class);

        if ($dispatcher === null) {
            $dispatcher = $this->createMock(EventDispatcherInterface::class);
            $dispatcher->method('dispatch')->willReturnCallback(function ($event) {
                return $event;
            });
        }

        if ($validator === null) {
            $validator = $this->createMock(ValidatorInterface::class);
            $validator->method('validate')->willReturn(new ConstraintViolationList());
        }

        if ($configuration === null) {
            $configuration = SystemConfigurationFactory::createStub([
                'defaults' => [
                    'customer' => [
                        'timezone' => 'Europe/Vienna',
                        'country' => 'IN',
                        'currency' => 'RUB',
                    ]
                ]
            ]);
        }

        return new CustomerService($repository, $configuration, $validator, $dispatcher);
    }

    public function testSaveNewCustomerHasValidationError(): void
    {
        $constraints = new ConstraintViolationList();
        $constraints->add(new ConstraintViolation('toooo many tests', 'abc.def', [], '$root', 'begin', 4, null, null, null, '$cause'));

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn($constraints);

        $sut = $this->getSut(null, $validator);

        $this->expectException(ValidationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Validation Failed');

        $sut->saveCustomer(new Customer('foo'));
    }

    public function testUpdateDispatchesEvents(): void
    {
        $Customer = $this->createMock(Customer::class);
        $Customer->method('getId')->willReturn(1);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->willReturnCallback(function ($event) use ($Customer): CustomerUpdatePreEvent|CustomerUpdatePostEvent {
            if ($event instanceof CustomerUpdatePostEvent) {
                self::assertSame($Customer, $event->getCustomer());
            } elseif ($event instanceof CustomerUpdatePreEvent) {
                self::assertSame($Customer, $event->getCustomer());
            } else {
                $this->fail('Invalid event received');
            }

            return $event;
        });

        $sut = $this->getSut($dispatcher);

        $sut->saveCustomer($Customer);
    }

    public function testCreateNewCustomerDispatchesEvents(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->willReturnCallback(function ($event): CustomerMetaDefinitionEvent|CustomerCreateEvent {
            if (!$event instanceof CustomerMetaDefinitionEvent && !$event instanceof CustomerCreateEvent) {
                $this->fail('Invalid event received');
            }

            return $event;
        });

        $sut = $this->getSut($dispatcher);

        $customer = $sut->createNewCustomer('');

        self::assertSame('Europe/Vienna', $customer->getTimezone());
        self::assertSame('IN', $customer->getCountry());
        self::assertSame('RUB', $customer->getCurrency());
    }

    public function testSaveNewCustomerDispatchesEvents(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->willReturnCallback(function ($event): CustomerCreatePreEvent|CustomerCreatePostEvent {
            if (!$event instanceof CustomerCreatePreEvent && !$event instanceof CustomerCreatePostEvent) {
                $this->fail('Invalid event received');
            }

            return $event;
        });

        $sut = $this->getSut($dispatcher);

        $Customer = new Customer('foo');
        $sut->saveCustomer($Customer);
    }

    /**
     * @param \Closure(\DateTimeInterface): string $expected
     */
    #[DataProvider('getTestData')]
    public function testCustomerNumber(string $format, \Closure $expected): void
    {
        $timezone = 'Europe/Vienna';
        $configuration = SystemConfigurationFactory::createStub([
            'defaults' => [
                'customer' => [
                    'timezone' => $timezone,
                    'country' => 'IN',
                    'currency' => 'RUB',
                ]
            ],
            'customer' => [
                'number_format' => $format
            ]
        ]);

        $sut = $this->getSut(null, null, $configuration);

        // the customer number uses the date in the customer timezone
        $date = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        $customer = $sut->createNewCustomer('Test');

        self::assertEquals($expected($date), $customer->getNumber());
    }

    public function testCustomerNumberIncrementsForMultipleCreateCallsOnSameInstance(): void
    {
        $configuration = SystemConfigurationFactory::createStub([
            'defaults' => [
                'customer' => [
                    'timezone' => 'Europe/Vienna',
                    'country' => 'IN',
                    'currency' => 'RUB',
                ]
            ],
            'customer' => [
                'number_format' => '{cc,1}',
            ]
        ]);

        $sut = $this->getSut(null, null, $configuration);

        $customer1 = $sut->createNewCustomer('A');
        $customer2 = $sut->createNewCustomer('B');
        $customer3 = $sut->createNewCustomer('C');

        // countCustomer() is mocked and returns 0, the formatter normalizes increaseBy=0 to 1,
        // so the first generated number is 2. The in-instance counter must bump subsequent calls.
        self::assertEquals('2', $customer1->getNumber());
        self::assertEquals('3', $customer2->getNumber());
        self::assertEquals('4', $customer3->getNumber());
    }

    /**
     * @return array<int, array{0: string, 1: \Closure(\DateTimeInterface): string}>
     */
    public static function getTestData(): array
    {
        $literal = static fn (string $value): \Closure => static fn (): string => $value;
        $date = static fn (string $format): \Closure => static fn (\DateTimeInterface $d): string => $d->format($format);
        $yearLong = static fn (int $add): \Closure => static fn (\DateTimeInterface $d): string => (string) ((int) $d->format('Y') + $add);
        $yearShort = static fn (int $add): \Closure => static fn (\DateTimeInterface $d): string => (string) ((int) $d->format('y') + $add);
        $monthShort = static fn (int $add): \Closure => static fn (\DateTimeInterface $d): string => (string) ((int) $d->format('m') + $add);
        $dayShort = static fn (int $add): \Closure => static fn (\DateTimeInterface $d): string => (string) ((int) $d->format('d') + $add);

        return [
            // simple tests for single calls
            ['{cc,1}', $literal('2')],
            ['{cc,2}', $literal('02')],
            ['{cc,3}', $literal('002')],
            ['{cc,4}', $literal('0002')],
            ['{Y}', $date('Y')],
            ['{y}', $date('y')],
            ['{M}', $date('m')],
            ['{m}', $date('n')],
            ['{D}', $date('d')],
            ['{d}', $date('j')],
            // number formatting
            ['{Y,6}', static fn (\DateTimeInterface $d): string => '00' . $d->format('Y')],
            ['{M,3}', static fn (\DateTimeInterface $d): string => '0' . $d->format('m')],
            ['{D,3}', static fn (\DateTimeInterface $d): string => '0' . $d->format('d')],
            // increment dates
            ['{YY}', $yearLong(1)],
            ['{YY+1}', $yearLong(1)],
            ['{YY+2}', $yearLong(2)],
            ['{YY+3}', $yearLong(3)],
            ['{YY-1}', $yearLong(-1)],
            ['{YY-2}', $yearLong(-2)],
            ['{YY-3}', $yearLong(-3)],
            ['{yy}', $yearShort(1)],
            ['{yy+1}', $yearShort(1)],
            ['{yy+2}', $yearShort(2)],
            ['{yy+3}', $yearShort(3)],
            ['{yy-1}', $yearShort(-1)],
            ['{yy-2}', $yearShort(-2)],
            ['{yy-3}', $yearShort(-3)],
            ['{MM}', $monthShort(1)], // cast to int removes leading zero
            ['{MM+1}', $monthShort(1)], // cast to int removes leading zero
            ['{MM+2}', $monthShort(2)], // cast to int removes leading zero
            ['{MM+3}', $monthShort(3)], // cast to int removes leading zero
            ['{DD}', $dayShort(1)], // cast to int removes leading zero
            ['{DD+1}', $dayShort(1)], // cast to int removes leading zero
            ['{DD+2}', $dayShort(2)], // cast to int removes leading zero
            ['{DD+3}', $dayShort(3)], // cast to int removes leading zero
        ];
    }
}
