<?php

namespace TomatoPHP\FilamentPayments\Services\Drivers;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use PaypalServerSdkLib\Authentication\ClientCredentialsAuthCredentialsBuilder;
use PaypalServerSdkLib\Controllers\OrdersController;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Logging\LoggingConfigurationBuilder;
use PaypalServerSdkLib\Logging\RequestLoggingConfigurationBuilder;
use PaypalServerSdkLib\Logging\ResponseLoggingConfigurationBuilder;
use PaypalServerSdkLib\Models\Builders\AmountWithBreakdownBuilder;
use PaypalServerSdkLib\Models\Builders\NameBuilder;
use PaypalServerSdkLib\Models\Builders\OrderApplicationContextBuilder;
use PaypalServerSdkLib\Models\Builders\OrderRequestBuilder;
use PaypalServerSdkLib\Models\Builders\PayerBuilder;
use PaypalServerSdkLib\Models\Builders\PurchaseUnitRequestBuilder;
use PaypalServerSdkLib\Models\CheckoutPaymentIntent;
use PaypalServerSdkLib\Models\OrderStatus;
use PaypalServerSdkLib\Models\PaypalExperienceUserAction;
use PaypalServerSdkLib\Models\ShippingPreference;
use PaypalServerSdkLib\PaypalServerSdkClientBuilder;
use Psr\Log\LogLevel;
use TomatoPHP\FilamentPayments\Facades\FilamentPayments;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentCurrency;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentGateway;

class Paypal extends Driver
{
    /**
     * Get PayPal client instance
     *
     * @param array $gatewayParameters
     * @return mixed
     */
    private static function getClient(array $gatewayParameters)
    {
        return PaypalServerSdkClientBuilder::init()
            ->clientCredentialsAuthCredentials(
                ClientCredentialsAuthCredentialsBuilder::init(
                    $gatewayParameters['client_id'],
                    $gatewayParameters['secret']
                )
            )
            ->environment($gatewayParameters['mode'] == 'live' ? Environment::PRODUCTION : Environment::SANDBOX)
            ->loggingConfiguration(
                LoggingConfigurationBuilder::init()
                    ->level(LogLevel::INFO)
                    ->requestConfiguration(RequestLoggingConfigurationBuilder::init()->body(true))
                    ->responseConfiguration(ResponseLoggingConfigurationBuilder::init()->headers(true))
            )
            ->build();
    }

    public static function process(Model $payment): false|string
    {
        try {
            $gatewayParameters = $payment->gateway->gateway_parameters;
            $client = self::getClient($gatewayParameters);
            $ordersController = new OrdersController($client);

            $collect = [
                'body' => OrderRequestBuilder::init(
                    CheckoutPaymentIntent::CAPTURE,
                    [
                        PurchaseUnitRequestBuilder::init(
                            AmountWithBreakdownBuilder::init(
                                $payment->method_currency,
                                number_format($payment->amount + $payment->charge, 2, '.', '')
                            )->build()
                        )->build()
                    ]
                )
                    ->payer(PayerBuilder::init()->payerId($payment->trx)->name(NameBuilder::init()->givenName($payment->user->name)->build())->build())
                    ->applicationContext(OrderApplicationContextBuilder::init()
                        ->returnUrl(route('payments.callback', ['gateway' => 'Paypal', 'session' => $payment->trx]))
                        ->cancelUrl(route('payment.cancel', ['trx' => $payment->trx]))
                        ->brandName(config('app.name', 'FilamentPayments'))
                        ->shippingPreference(ShippingPreference::NO_SHIPPING)
                        ->userAction(PaypalExperienceUserAction::PAY_NOW)
                        ->build())
                    ->build(),
                'prefer' => 'return=minimal'
            ];

            $apiResponse = $ordersController->createOrder($collect);
            $responseData = $apiResponse->getResult();

            if (!is_null($responseData->getId())) {
                $send['session'] = $responseData->getId();

                // Find the approval URL
                foreach ($responseData->getLinks() as $link) {
                    if ($link->getRel() == 'approve') {
                        $send['redirect'] = $link->getHref();
                        break;
                    }
                }

                return json_encode($send);
            }

            $send['error'] = true;
            $send['message'] = 'Could not create PayPal order: ' . json_encode($responseData);
            return json_encode($send);
        } catch (Exception $e) {
            $send['error'] = true;
            $send['message'] = $e->getMessage();
            return json_encode($send);
        }
    }

    public static function verify(Request $request): \Illuminate\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
    {
        try {
            $gatewayData = FilamentPayments::loadPaymentGatewayModelClass()::where('alias', 'Paypal')->orderBy('id', 'desc')->firstOrFail();
            $gatewayParameter = $gatewayData->gateway_parameters;

            // Get token and session from request
            $token = $request->get('token');
            $sessionId = $request->get('session');

            $payment = FilamentPayments::loadPaymentModelClass()::where('trx', $sessionId)
                ->where('status', 0)
                ->firstOrFail();

            $collect = [
                'id' => $token,
                'prefer' => 'return=minimal'
            ];

            $client = self::getClient($gatewayParameter);
            $ordersController = new OrdersController($client);

            // Capture the order
            $response = $ordersController->captureOrder($collect);
            $responseData = $response->getResult();

            if (
                !is_null($responseData->getStatus()) &&
                $responseData->getStatus() == OrderStatus::COMPLETED
            ) {
                self::paymentDataUpdate($payment);
                return redirect($payment->success_url);
            }

            // Payment failed
            self::paymentDataUpdate($payment, true);
            return redirect($payment->failed_url);
        } catch (Exception $e) {
            self::paymentDataUpdate($payment, true);
            return redirect($payment->failed_url);
        }
    }

    public function integration(): array
    {
        return PaymentGateway::make('Paypal')
            ->alias('Paypal')
            ->status(true)
            ->crypto(false)
            ->gateway_parameters([
                "client_id" => "",
                "secret" => "",
                "mode" => ""
            ])
            ->supported_currencies([
                PaymentCurrency::make('USD')
                    ->symbol('$')
                    ->rate(1)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.2)
                    ->percent_charge(2.9)
                    ->toArray(),

                PaymentCurrency::make('EUR')
                    ->symbol('€')
                    ->rate(0.93)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.35)
                    ->percent_charge(2.9)
                    ->toArray(),

                PaymentCurrency::make('GBP')
                    ->symbol('£')
                    ->rate(0.75)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.35)
                    ->percent_charge(2.9)
                    ->toArray(),

                PaymentCurrency::make('AUD')
                    ->symbol('A$')
                    ->rate(1.50)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.30)
                    ->percent_charge(2.6)
                    ->toArray(),

                PaymentCurrency::make('CAD')
                    ->symbol('C$')
                    ->rate(1.35)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.30)
                    ->percent_charge(2.9)
                    ->toArray(),

                PaymentCurrency::make('JPY')
                    ->symbol('¥')
                    ->rate(140)
                    ->minimum_amount(100)
                    ->maximum_amount(100000)
                    ->fixed_charge(40)
                    ->percent_charge(3.6)
                    ->toArray(),

                PaymentCurrency::make('CNY')
                    ->symbol('¥')
                    ->rate(7.00)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(2.50)
                    ->percent_charge(2.9)
                    ->toArray(),

                PaymentCurrency::make('INR')
                    ->symbol('₹')
                    ->rate(83)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(3.00)
                    ->percent_charge(3.0)
                    ->toArray(),

                PaymentCurrency::make('BRL')
                    ->symbol('R$')
                    ->rate(5.20)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0.60)
                    ->percent_charge(3.4)
                    ->toArray(),

                PaymentCurrency::make('MXN')
                    ->symbol('$')
                    ->rate(18.00)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(4.00)
                    ->percent_charge(3.0)
                    ->toArray(),
            ])
            ->toArray();
    }
}
