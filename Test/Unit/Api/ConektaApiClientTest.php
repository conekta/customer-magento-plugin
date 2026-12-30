<?php
namespace Conekta\Payments\Test\Unit\Api;

use Conekta\Payments\Api\ConektaApiClient;
use Conekta\Payments\Helper\Data as HelperData;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class ConektaApiClientTest extends TestCase
{
    private const API_VERSION_ACCEPT = 'application/vnd.conekta-v2.3.0+json';

    private array $history;
    private MockHandler $responses;
    private ConektaApiClient $apiClient;

    protected function setUp(): void
    {
        $this->history = [];
        $this->responses = new MockHandler();
        $stack = HandlerStack::create($this->responses);
        $stack->push(Middleware::history($this->history));

        $helperData = $this->createMock(HelperData::class);
        $helperData->method('getPrivateKey')->willReturn('key_test');

        $this->apiClient = new ConektaApiClient(new Client(['handler' => $stack]), $helperData);
    }

    public function testCreateOrderSendsApiVersion230AndCheckoutParams(): void
    {
        $this->respondWith(['id' => 'ord_1', 'object' => 'order', 'checkout' => ['id' => 'chk_1', 'object' => 'checkout']]);

        $order = $this->apiClient->createOrder([
            'currency' => 'MXN',
            'customer_info' => ['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '5555555555'],
            'line_items' => [['name' => 'Box', 'unit_price' => 1000, 'quantity' => 1]],
            'checkout' => [
                'type' => 'Integration',
                'allowed_payment_methods' => ['card', 'cash', 'bank_transfer'],
                'monthly_installments_enabled' => false,
                'on_demand_enabled' => false,
                'force_3ds_flow' => false,
            ],
        ]);

        $request = $this->lastRequest();
        $body = $this->lastBody();
        $this->assertSame('chk_1', $order->getCheckout()->getId());
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/orders', $request->getUri()->getPath());
        $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        $this->assertSame('Bearer key_test', $request->getHeaderLine('Authorization'));
        $this->assertSame(['card', 'cash', 'bank_transfer'], $body['checkout']['allowed_payment_methods']);
        $this->assertSame('Integration', $body['checkout']['type']);
        $this->assertArrayNotHasKey('excluded_payment_methods', $body['checkout']);
    }

    public function testUpdateOrderSendsSameBodyWithApiVersion230(): void
    {
        $this->respondWith(['id' => 'ord_1', 'object' => 'order']);
        $orderParams = [
            'currency' => 'MXN',
            'line_items' => [['name' => 'Box', 'unit_price' => 1000, 'quantity' => 1]],
            'checkout' => ['allowed_payment_methods' => ['card'], 'monthly_installments_enabled' => false],
            'metadata' => ['quote_id' => '12'],
        ];

        $this->apiClient->updateOrder('ord_1', $orderParams);

        $request = $this->lastRequest();
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/orders/ord_1', $request->getUri()->getPath());
        $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        $this->assertEquals($orderParams, $this->lastBody());
    }

    public function testGetOrderReadsFieldsUsedByWebhookAndEmbedFormFromApiVersion230Response(): void
    {
        $this->respondWith([
            'id' => 'ord_1',
            'object' => 'order',
            'amount' => 159900,
            'currency' => 'MXN',
            'payment_status' => 'paid',
            'is_refundable' => true,
            'processing_mode' => 'ecommerce',
            'external_reference' => 'ext_1',
            'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://3ds.example', 'return_url' => 'https://shop.example']],
            'checkout' => [
                'id' => 'chk_1',
                'object' => 'checkout',
                'allowed_payment_methods' => ['card'],
                'monthly_installments_enabled' => false,
                'on_demand_enabled' => false,
                'force_3ds_flow' => false,
                'expires_at' => 1893456000,
            ],
            'charges' => ['object' => 'list', 'has_more' => false, 'data' => [[
                'id' => 'chg_1',
                'object' => 'charge',
                'amount' => 159900,
                'status' => 'paid',
                'order_id' => 'ord_1',
                'customer_id' => 'cus_1',
                'is_refundable' => true,
                'payment_method' => ['object' => 'cash_payment', 'type' => 'oxxo', 'reference' => '9300', 'barcode_url' => 'https://barcode.example'],
            ]]],
        ]);

        $order = $this->apiClient->getOrderByID('ord_1');

        $request = $this->lastRequest();
        $charge = $order->getCharges()->getData()[0];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/orders/ord_1', $request->getUri()->getPath());
        $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        $this->assertSame('paid', $order->getPaymentStatus());
        $this->assertSame(159900, $order->getAmount());
        $this->assertSame(['card'], $order->getCheckout()->getAllowedPaymentMethods());
        $this->assertSame(1893456000, $order->getCheckout()->getExpiresAt());
        $this->assertSame('chg_1', $charge->getId());
        $this->assertSame('9300', $charge->getPaymentMethod()->getReference());
    }

    public function testGetOrderKeepsNullFieldsOfApiVersion230AsNull(): void
    {
        $this->respondWith([
            'id' => 'ord_1',
            'object' => 'order',
            'amount' => 159900,
            'currency' => 'MXN',
            'payment_status' => 'pending_payment',
            'charges' => null,
            'checkout' => null,
            'discount_lines' => null,
            'shipping_lines' => null,
            'tax_lines' => null,
            'shipping_contact' => null,
            'next_action' => null,
            'external_reference' => null,
        ]);

        $order = $this->apiClient->getOrderByID('ord_1');

        $this->assertSame('pending_payment', $order->getPaymentStatus());
        $this->assertSame(159900, $order->getAmount());
        $this->assertNull($order->getCharges());
        $this->assertNull($order->getCheckout());
        $this->assertNull($order->getDiscountLines());
        $this->assertNull($order->getShippingContact());
    }

    public function testCustomerWithoutPaymentSourcesKeepsNullFields(): void
    {
        $this->respondWith(['id' => 'cus_1', 'object' => 'customer', 'name' => 'Ana', 'email' => 'ana@example.com', 'payment_sources' => null, 'shipping_contacts' => null]);

        $customer = $this->apiClient->findCustomerByID('cus_1');

        $this->assertSame('cus_1', $customer->getId());
        $this->assertNull($customer->getPaymentSources());
        $this->assertNull($customer->getShippingContacts());
    }

    public function testOrderRefundSendsApiVersion230AndExposesRefundId(): void
    {
        $this->respondWith([
            'id' => 'ord_1',
            'object' => 'order',
            'charges' => ['object' => 'list', 'has_more' => false, 'data' => [[
                'id' => 'chg_1',
                'object' => 'charge',
                'refunds' => ['object' => 'list', 'has_more' => false, 'data' => [[
                    'id' => 'ref_1', 'object' => 'refund', 'amount' => -50000, 'created_at' => 1700000000,
                ]]],
            ]]],
        ]);

        $refund = $this->apiClient->orderRefund('ord_1', ['reason' => 'requested_by_client', 'amount' => 50000]);

        $request = $this->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/orders/ord_1/refunds', $request->getUri()->getPath());
        $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        $this->assertEquals(['reason' => 'requested_by_client', 'amount' => 50000], $this->lastBody());
        $this->assertSame('ref_1', $refund->getCharges()->getData()[0]->getRefunds()->getData()[0]->getId());
    }

    public function testWebhookCallsSendApiVersion230(): void
    {
        $this->respondWith(['object' => 'list', 'has_more' => false, 'data' => []]);
        $this->respondWith(['id' => 'wh_1', 'url' => 'https://shop.example/conekta/webhook']);
        $this->respondWith(['id' => 'wh_1', 'url' => 'https://shop.example/conekta/webhook/new']);

        $this->apiClient->getWebhooks();
        $this->apiClient->createWebhook(['url' => 'https://shop.example/conekta/webhook']);
        $created = $this->lastBody();
        $updated = $this->apiClient->updateWebhook('wh_1', ['url' => 'https://shop.example/conekta/webhook/new']);

        $requests = array_map(fn (array $transaction) => $transaction['request'], $this->history);
        $this->assertSame(['GET /webhooks', 'POST /webhooks', 'PUT /webhooks/wh_1'], array_map(
            fn (RequestInterface $request) => $request->getMethod() . ' ' . $request->getUri()->getPath(),
            $requests
        ));
        foreach ($requests as $request) {
            $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        }
        $this->assertSame(['url' => 'https://shop.example/conekta/webhook'], $created);
        $this->assertSame(['url' => 'https://shop.example/conekta/webhook/new'], $this->lastBody());
        $this->assertSame('wh_1', $updated->getId());
    }

    public function testChargeAndCustomerCallsSendApiVersion230(): void
    {
        $this->respondWith(['id' => 'chg_1', 'object' => 'charge', 'amount' => 1000, 'status' => 'pending_payment']);
        $this->respondWith(['id' => 'chg_1', 'object' => 'charge']);
        $this->respondWith(['id' => 'cus_1', 'object' => 'customer', 'name' => 'Ana', 'email' => 'ana@example.com']);
        $this->respondWith(['id' => 'cus_1', 'object' => 'customer', 'name' => 'Ana', 'email' => 'ana@example.com']);

        $this->apiClient->createOrderCharge('ord_1', ['payment_method' => ['type' => 'cash']]);
        $this->apiClient->updateCharge('chg_1', ['reference_id' => '000000123']);
        $this->apiClient->createCustomer(['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '5555555555']);
        $customer = $this->apiClient->findCustomerByID('cus_1');

        $requests = array_map(fn (array $transaction) => $transaction['request'], $this->history);
        $this->assertSame(['POST /orders/ord_1/charges', 'PUT /charges/chg_1', 'POST /customers', 'GET /customers/cus_1'], array_map(
            fn (RequestInterface $request) => $request->getMethod() . ' ' . $request->getUri()->getPath(),
            $requests
        ));
        foreach ($requests as $request) {
            $this->assertSame(self::API_VERSION_ACCEPT, $request->getHeaderLine('Accept'));
        }
        $this->assertSame('cus_1', $customer->getId());
    }

    private function respondWith(array $body): void
    {
        $this->responses->append(new Response(200, ['Content-Type' => 'application/json'], json_encode($body)));
    }

    private function lastRequest(): RequestInterface
    {
        return end($this->history)['request'];
    }

    private function lastBody(): array
    {
        return json_decode((string) $this->lastRequest()->getBody(), true);
    }
}
