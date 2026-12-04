<?php
namespace Edpay\Payment\Controller\Webhook;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Framework\Controller\Result\JsonFactory;

class Index extends Action implements CsrfAwareActionInterface
{
    protected $resultJsonFactory;
    protected $orderFactory;
    protected $paymentCollectionFactory;
    protected $resourceConnection;

    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Sales\Model\ResourceModel\Order\Payment\CollectionFactory $paymentCollectionFactory,
        ResourceConnection $resourceConnection
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderFactory = $orderFactory;
        $this->paymentCollectionFactory = $paymentCollectionFactory;
        $this->resourceConnection = $resourceConnection;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();
        $payload = file_get_contents('php://input');
        $signatureHeader = (string) $this->getRequest()->getHeader('Payment-Signature');

        $scopeConfig = \Magento\Framework\App\ObjectManager::getInstance()->get(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $secret = trim((string) $scopeConfig->getValue('payment/edpay_gateway/webhook_secret'));
        $toleranceConfig = $scopeConfig->getValue('payment/edpay_gateway/webhook_tolerance_seconds');
        $tolerance = filter_var($toleranceConfig === null || $toleranceConfig === '' ? 300 : $toleranceConfig, FILTER_VALIDATE_INT);
        $tolerance = $tolerance !== false && $tolerance >= 0 ? $tolerance : 300;
        $signatureFields = [];
        foreach (explode(',', $signatureHeader) as $field) {
            $parts = explode('=', trim($field), 2);
            if (count($parts) === 2 && in_array($parts[0], ['t', 'v1'], true)) {
                if (array_key_exists($parts[0], $signatureFields)) {
                    $signatureFields[$parts[0]] = null;
                    break;
                }
                $signatureFields[$parts[0]] = trim($parts[1]);
            }
        }
        $timestamp = $signatureFields['t'] ?? '';
        $signature = $signatureFields['v1'] ?? '';
        $signedAt = preg_match('/^\d+$/', $timestamp) ? filter_var($timestamp, FILTER_VALIDATE_INT) : false;
        $validHeader = $signedAt !== false && preg_match('/^[a-f0-9]{64}$/i', $signature);
        $validTimestamp = $validHeader && abs(time() - $signedAt) <= $tolerance;
        $expected = $validTimestamp ? hash_hmac('sha256', $timestamp . '.' . $payload, $secret) : '';

        if ($payload === '' || $secret === '' || $signatureHeader === '' || !$validTimestamp
            || !hash_equals($expected, strtolower($signature))) {
            return $result->setHttpResponseCode(401)->setData(['error' => 'Invalid webhook signature']);
        }

        $event = json_decode($payload, true);
        if (!$event || empty($event['type'])) {
            return $result->setHttpResponseCode(400)->setData(['error' => 'Invalid JSON payload']);
        }

        if ($event['type'] === 'payment.succeeded') {
            $data = $event['data'] ?? [];
            $reference = (string) ($data['reference'] ?? '');
            $paymentId = (string) ($data['id'] ?? '');
            $payloadEventId = trim((string) ($event['id'] ?? ''));
            $headerEventId = trim((string) $this->getRequest()->getHeader('Payment-Event-Id'));
            if ($payloadEventId !== '' && $headerEventId !== '' && !hash_equals($payloadEventId, $headerEventId)) {
                return $result->setHttpResponseCode(400)->setData(['error' => 'Webhook event identifier mismatch']);
            }
            $eventId = $payloadEventId !== '' ? $payloadEventId : $headerEventId;
            if ($eventId === '' || strlen($eventId) > 128 || $reference === '' || $paymentId === '') {
                return $result->setHttpResponseCode(400)->setData(['error' => 'Missing or invalid webhook event identifier']);
            }

            $payments = $this->paymentCollectionFactory->create()->addFieldToFilter('method', 'edpay_gateway');
            $orderId = null;
            $payment = null;
            foreach ($payments as $candidatePayment) {
                if ($candidatePayment->getAdditionalInformation('edpay_payment_reference') === $reference) {
                    $payment = $candidatePayment;
                    $orderId = (int) $candidatePayment->getParentId();
                    break;
                }
            }
            if (!$orderId || !$payment || ($data['status'] ?? '') !== 'succeeded' || !isset($data['amount_minor'])) {
                return $result->setHttpResponseCode(409)->setData(['error' => 'Payment reference, status, amount, or currency mismatch']);
            }

            // A payment ID stored during checkout creation is a correlation value, not
            // evidence that the payment was settled. Serialize all webhook deliveries
            // for this order, then atomically claim the event and invoice the order.
            $connection = $this->resourceConnection->getConnection();
            $eventTable = $this->resourceConnection->getTableName('edpay_webhook_events');
            $orderTable = $this->resourceConnection->getTableName('sales_order');
            $connection->beginTransaction();
            $transactionOpen = true;
            try {
                $lockedOrderId = $connection->fetchOne(
                    'SELECT entity_id FROM ' . $connection->quoteIdentifier($orderTable) . ' WHERE entity_id = ? FOR UPDATE',
                    [$orderId]
                );
                if (!$lockedOrderId) {
                    $connection->rollBack();
                    $transactionOpen = false;
                    return $result->setHttpResponseCode(404)->setData(['error' => 'Mapped order not found']);
                }

                $existingByEvent = $connection->fetchRow(
                    $connection->select()->from($eventTable)->where('event_id = ?', $eventId)->limit(1)
                );
                $existingByPayment = $connection->fetchRow(
                    $connection->select()->from($eventTable)->where('payment_id = ?', $paymentId)->limit(1)
                );
                if ($existingByEvent || $existingByPayment) {
                    $amountMinor = (int) $data['amount_minor'];
                    $currency = strtoupper((string) ($data['currency'] ?? ''));
                    $existingRows = array_filter([$existingByEvent, $existingByPayment]);
                    $isSameSettlement = true;
                    foreach ($existingRows as $existing) {
                        if ((int) $existing['order_id'] !== $orderId
                            || !hash_equals((string) $existing['reference'], $reference)
                            || !hash_equals((string) $existing['payment_id'], $paymentId)
                            || (int) $existing['amount_minor'] !== $amountMinor
                            || strtoupper((string) $existing['currency']) !== $currency) {
                            $isSameSettlement = false;
                            break;
                        }
                    }
                    if ($existingByEvent && !hash_equals((string) $existingByEvent['event_id'], $eventId)) {
                        $isSameSettlement = false;
                    }
                    $connection->rollBack();
                    $transactionOpen = false;
                    return $isSameSettlement
                        ? $result->setHttpResponseCode(200)->setData(['status' => 'success', 'duplicate' => true])
                        : $result->setHttpResponseCode(409)->setData(['error' => 'Webhook event conflicts with an existing settlement']);
                }

                $order = $this->orderFactory->create()->load($orderId);
                $storedPaymentId = (string) $payment->getAdditionalInformation('edpay_payment_id');
                if (!$order->getId() || $storedPaymentId === '' || !hash_equals($storedPaymentId, $paymentId)
                    || (int) $data['amount_minor'] !== (int) round((float) $order->getGrandTotal() * 100)
                    || strtoupper((string) ($data['currency'] ?? '')) !== strtoupper((string) $order->getOrderCurrencyCode())) {
                    $connection->rollBack();
                    $transactionOpen = false;
                    return $result->setHttpResponseCode(409)->setData(['error' => 'Payment reference, ID, amount, or currency mismatch']);
                }
                if (!$order->canInvoice()) {
                    $connection->rollBack();
                    $transactionOpen = false;
                    return $result->setHttpResponseCode(409)->setData(['error' => 'Order cannot be invoiced']);
                }

                $connection->insert($eventTable, [
                    'event_id' => $eventId,
                    'payment_id' => $paymentId,
                    'reference' => $reference,
                    'order_id' => $orderId,
                    'amount_minor' => (int) $data['amount_minor'],
                    'currency' => strtoupper((string) $data['currency']),
                ]);

                $invoice = $order->prepareInvoice();
                if (!$invoice) {
                    throw new \RuntimeException('Unable to prepare Magento invoice for EDPay settlement');
                }
                $invoice->register()->pay();
                $order->addRelatedObject($invoice);
                $order->setState(Order::STATE_PROCESSING);
                $order->setStatus(Order::STATE_PROCESSING);
                $order->addCommentToStatusHistory((string) __('EDPay payment confirmed (transaction ID: %1; payment method: %2).', $paymentId, $data['method'] ?? 'Not provided'));
                $order->save();
                $connection->commit();
                $transactionOpen = false;
            } catch (\Throwable $exception) {
                if ($transactionOpen) {
                    $connection->rollBack();
                }
                return $result->setHttpResponseCode(500)->setData(['error' => 'Unable to process EDPay payment confirmation']);
            }
        }

        return $result->setData(['status' => 'success']);
    }
}
