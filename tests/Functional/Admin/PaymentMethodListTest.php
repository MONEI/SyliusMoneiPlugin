<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Functional\Admin;

use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\SyliusPlugin\Tests\Functional\MoneiMockHandler;
use Monei\SyliusPlugin\Tests\Functional\MoneiTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/** The admin payment method list: the marks of each MONEI method on Sylius 2.3, the stock list on 2.2. */
final class PaymentMethodListTest extends MoneiTestCase
{
    public function testMoneiRowsShowTheMarkOfTheMethodAndOtherRowsKeepTheStockCell(): void
    {
        $this->createMoneiPaymentMethod('A_MONEI');
        $this->createOfflinePaymentMethod('B_OFFLINE');
        $this->createMoneiPaymentMethod('C_BIZUM', ['payment_method' => 'bizum']);
        // No credentials, as after a disconnect: the stored MONEI method still picks the mark.
        $this->createMoneiPaymentMethod('D_PAYPAL_NO_KEY', ['payment_method' => 'paypal', 'api_key' => '']);
        $this->loginAdmin();
        if ($this->hasStockLogoTemplate()) {
            MoneiMockHandler::appendFor('GET /allowed-payment-methods', new Response(200, ['Content-Type' => 'application/json'], '{"paymentMethods":["card"],"metadata":{"card":{"brands":["visa","mastercard","maestro"]}}}'));
        }

        $page = $this->client->request('GET', '/admin/payment-methods/?sorting[name]=desc');
        self::assertResponseIsSuccessful();

        $moneiRow = $this->row($page, 'A_MONEI');
        if (!$this->hasStockLogoTemplate()) {
            // Sylius 2.2: the stock name cell for every method, no logos.
            self::assertSame('A_MONEI', $moneiRow->filterXPath('descendant::div['.self::cssClass('fw-medium').']')->text());
            self::assertCount(0, $page->filterXPath('//table//img'));

            return;
        }

        $logo = 'descendant::div['.self::cssClass('payment-method-list__logo').']';
        $marks = 'descendant::span['.self::cssClass('payment-method-list__method').']/img';
        $file = static fn (Crawler $img): string => basename((string) $img->attr('src'), '.svg');
        // Card: the stock card icon in the box, the card brands of the MONEI account below the name.
        self::assertCount(1, $moneiRow->filterXPath($logo.'/*[local-name()="svg"]'));
        self::assertCount(0, $moneiRow->filterXPath($logo.'//img'));
        self::assertSame(['visa', 'master_card', 'maestro'], $moneiRow->filterXPath($marks)->each($file));
        // Other methods: their own mark in the box, no second row of marks.
        $bizumRow = $this->row($page, 'C_BIZUM');
        self::assertSame(['bizum'], $bizumRow->filterXPath($logo.'//img')->each($file));
        self::assertCount(0, $bizumRow->filterXPath($marks));
        self::assertSame(['paypal'], $this->row($page, 'D_PAYPAL_NO_KEY')->filterXPath($logo.'//img')->each($file));
        $offlineRow = $this->row($page, 'B_OFFLINE');
        self::assertCount(1, $offlineRow->filterXPath($logo.'/*[local-name()="svg"]'));
        self::assertCount(0, $offlineRow->filterXPath($logo.'//img'));
        // The list keeps the stock label and the sort by name with the plugin template.
        self::assertSame(['D_PAYPAL_NO_KEY', 'C_BIZUM', 'B_OFFLINE', 'A_MONEI'], $page->filterXPath('//h3['.self::cssClass('payment-method-list__name').']')->each(
            static fn (Crawler $name): string => $name->text(),
        ));
        self::assertContains('Payment method', $page->filterXPath('//table//thead//th')->each(static fn (Crawler $th): string => trim($th->text())));
    }

    /** Sylius 2.3 ships this template; 2.2 does not. */
    private function hasStockLogoTemplate(): bool
    {
        $twig = self::getContainer()->get('twig');
        \assert($twig instanceof Environment);

        return $twig->getLoader()->exists('@SyliusAdmin/payment_method/grid/field/name.html.twig');
    }

    private function row(Crawler $page, string $code): Crawler
    {
        $row = $page->filterXPath('//table//tbody/tr')->reduce(static fn (Crawler $tr): bool => str_contains($tr->text(), $code));
        self::assertCount(1, $row);

        return $row;
    }

    private static function cssClass(string $class): string
    {
        return \sprintf('contains(concat(" ", normalize-space(@class), " "), " %s ")', $class);
    }
}
