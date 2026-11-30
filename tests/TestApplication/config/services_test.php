<?php

declare(strict_types=1);

use Monei\Internal\GuzzleHttp\Client;
use Monei\Internal\GuzzleHttp\HandlerStack;
use Monei\SyliusPlugin\Connect\ConnectionStore;
use Monei\SyliusPlugin\Connect\ConnectService;
use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\Customer\CustomerService;
use Monei\SyliusPlugin\EventListener\CustomerDeleteListener;
use Monei\SyliusPlugin\Payment\PaymentLock;
use Monei\SyliusPlugin\Payment\StatusApplier;
use Monei\SyliusPlugin\Tests\Functional\MoneiLogHandler;
use Monei\SyliusPlugin\Tests\Functional\MoneiMockHandler;
use Monei\SyliusPlugin\Tests\TestApplication\src\ConcurrentPaymentWriteListener;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    if ('test' !== $container->env()) {
        return;
    }

    if ('1' === getenv('MONEI_TEST_WITHOUT_ENCRYPTION')) {
        $container->extension('sylius_payment', ['encryption' => ['enabled' => false]]);
    }

    $services = $container->services();

    $services->set('monei.test.mock_handler', MoneiMockHandler::class);

    $services->set('monei.test.handler_stack', HandlerStack::class)
        ->factory([HandlerStack::class, 'create'])
        ->args([service('monei.test.mock_handler')]);

    $services->set('monei.http_client', Client::class)
        ->args([['handler' => service('monei.test.handler_stack')]]);
    $services->set('monei.render_http_client', Client::class)
        ->args([['handler' => service('monei.test.handler_stack')]]);

    $services->set('monei.test.log_handler', MoneiLogHandler::class);

    // Above PaymentTransitionListener (priority 0).
    $services->set(ConcurrentPaymentWriteListener::class)
        ->args([service('doctrine.dbal.default_connection')])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_payment.transition.complete', 'priority' => 100]);

    // Tests fetch these before any plugin service uses them, so the container would remove them.
    $services->alias('monei.test.connect_service', ConnectService::class)->public();
    $services->alias('monei.test.connection_store', ConnectionStore::class)->public();
    $services->alias('monei.test.customer_mapping_store', CustomerMappingStore::class)->public();
    $services->alias('monei.test.customer_service', CustomerService::class)->public();
    $services->alias('monei.test.customer_delete_listener', CustomerDeleteListener::class)->public();
    $services->alias('monei.test.payment_lock', PaymentLock::class)->public();
    $services->alias('monei.test.status_applier', StatusApplier::class)->public();
};
