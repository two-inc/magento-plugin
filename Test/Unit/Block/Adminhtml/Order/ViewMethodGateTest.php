<?php
/**
 * Copyright © Two.inc All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Two\Gateway\Test\Unit\Block\Adminhtml\Order;

use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Two\Gateway\Block\Adminhtml\Order\View;
use Two\Gateway\Model\BrandOverlayRegistry;
use Two\Gateway\Model\Two;

/**
 * TWO-27628: the order view's details section shows on orders paid with
 * the base method or a registered brand overlay method, and on no others.
 */
class ViewMethodGateTest extends TestCase
{
    public static function cases(): array
    {
        return [
            // payment method code, expected, description
            [Two::CODE, true, 'base method'],
            ['acme_payment', true, 'registered brand overlay method'],
            ['other_payment', false, 'unregistered method that looks like an overlay method'],
            ['checkmo', false, 'unrelated method'],
        ];
    }

    #[DataProvider('cases')]
    public function testDetailsShowOnlyForThisModulesMethods(string $method, bool $expected, string $description): void
    {
        $payment = new class ($method) {
            public function __construct(private string $method)
            {
            }

            public function getMethod(): string
            {
                return $this->method;
            }
        };
        $order = new Order();
        $order->setData('payment', $payment);

        $block = (new \ReflectionClass(View::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(View::class, 'overlayRegistry'))
            ->setValue($block, new BrandOverlayRegistry(['acme' => 'acme_payment']));
        $block->setData('order', $order);

        $this->assertSame($expected, $block->isTwoStackMethod(), $description);
    }
}
