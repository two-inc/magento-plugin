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
    private const TEMPLATE = __DIR__ . '/../../../../../view/adminhtml/templates/order/view/view.phtml';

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
        $block = $this->block($method);

        $this->assertSame($expected, $block->isTwoStackMethod(), $description);
        $this->assertSame($expected, str_contains($this->render($block), 'Acme details'), $description);
    }

    private function block(string $method): View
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

        $block = $this->createPartialMock(
            View::class,
            ['getProductName', 'getTwoOrderSummary', 'getTwoOrderFulfillments']
        );
        $block->method('getProductName')->willReturn('Acme');
        $block->method('getTwoOrderSummary')->willReturn(null);
        $block->method('getTwoOrderFulfillments')->willReturn([]);
        (new \ReflectionProperty(View::class, 'overlayRegistry'))
            ->setValue($block, new BrandOverlayRegistry(['acme' => 'acme_payment']));
        $block->setData('order', $order);

        return $block;
    }

    private function render(View $block): string
    {
        ob_start();
        try {
            (static function (View $block): void {
                include self::TEMPLATE;
            })($block);
        } finally {
            $html = (string)ob_get_clean();
        }
        return $html;
    }
}
