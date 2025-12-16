<?php
/**
 * Class ApiController
 * @method Zend_Controller_Request_Abstract|null getRequest()
 */
class ApiController extends ApplicationController
{
    // ...

    public function paypalCaptureOrderAction(): void
    {
        $this->createResponsiveLegacyMvc()->disableRendering();

        $orderId = $this->getParamFetcherForGet()->getString("orderId");
        header('Content-Type: application/json');
        try {
            $paypal = new Payment_PayPal($this->getSystemAccountId());
            $captureResponse = $paypal->captureOrder($orderId);

            $order = $captureResponse['jsonResponse'];
            if (!$order instanceof Order) {
                $error = 'Unknown PAYPAL payment with no txnId or custom data';
                log_warning($error);
                throw new Exception($error);
            }

            $paymentMethodId = Constants\Payment::PM_PAYPAL;
            $txnId = $order->getId();
            $paymentStatus = $order->getStatus();
            $business = (string)$order->getPaymentSource()?->getPaypal()?->getBusinessName();
            $capture = $order->getPurchaseUnits()[0]?->getPayments()?->getCaptures()[0];
            $amount = $capture->getAmount()->getValue();
            $custom = $capture->getCustomId();
            $paymentDate = $capture->getCreateTime();
            $paymentGross = $capture->getSellerReceivableBreakdown()?->getGrossAmount()->getValue();

            if (
                !$txnId
                || !$custom
            ) {
                $error = 'Unknown PAYPAL payment with no txnId or custom data';
                log_warning($error);
                throw new Exception($error);
            }

            $customData = json_decode(base64_decode($custom), true);
            if (
                !is_array($customData)
                || !array_key_exists('tranCode', $customData)
            ) {
                $error = 'Unknown PAYPAL payment with invalid custom data';
                log_warning($error);
                throw new Exception($error);
            }
            $invoiceId = (int)$customData['InvoiceId'];
            $tranCode = $customData['tranCode'];

            log_debug(
                composeSuffix(
                    [
                        'txn_id' => $txnId,
                        'customData' => print_r($customData, true),
                    ]
                )
            );

            $invoice = $this->getInvoiceLoader()->load($invoiceId);
            if (!$invoice) {
                log_warning('Invoice doesnt exist ' . composeLogData(['InvoiceId' => $invoiceId]));
                throw new Exception('Invoice doesnt exist');
            }

            $pendingPayment = $this->getPaymentLoader()->loadByTranCode($tranCode);
            if (!$pendingPayment) {
                log_warning('Tmp payment record with tranCode doesnt exist ' . composeLogData(['tranCode' => $tranCode]));
                throw new Exception('Tmp payment record with tranCode doesnt exist');
            }

            if ($this->createPaymentExistenceChecker()->existByAccountIdAndTxnIdAndPaymentMethodId(
                accountId: $invoice->AccountId,
                txnId: $txnId,
                paymentMethodId: $paymentMethodId,
                amount: $amount
            )) {
                log_debug('PaymentTxnId ' . $txnId . ' already exist!');
                throw new Exception('PaymentTxnId ' . $txnId . ' already exist!');
            }

            $pendingPayment->Delete();

            $editorUserId = $this->getEditorUserId() ?? $this->getUserLoader()->loadSystemUserId();
            $auditMetadata = new AuditMetadata(editorUserId: $editorUserId, operationDate: $this->getCurrentDateUtc());
            log_debug('Verified payment!' . composeSuffix(['Transaction type payinvoice']));

            if ($paymentStatus !== 'COMPLETED') {
                $invoice->Reload();
                $note = $invoice->Note;
                $note .= "\n" . "We received the information about the payment ( " .
                    ($paymentDate ? 'payment_date:' . $paymentDate . '; ' : '') .
                    ($paymentStatus ? 'payment_status:' . $paymentStatus . '; ' : '') .
                    ($business ? 'business:' . $business . '; ' : '') .
                    'txn_id:' . $txnId . '; ' .
                    ($paymentGross ? 'payment_gross:' . $paymentGross . '; ' : '') .
                    ") but Paypal did not confirm the payment";
                log_debug($note);
                $invoice->changeNote(note: $note, auditMetadata: $auditMetadata);
                $this->getInvoiceWriteRepository()->save($invoice);
                throw new Exception('Paypal did not confirm the payment');
            }

            $this->getInvoicePaymentManager()->add(
                $invoiceId,
                $paymentMethodId,
                $amount,
                $editorUserId,
                $txnId,
                null,
                $txnId
            );

            $note = $invoice->Note;

            // reload invoice object before updating status
            $invoice->Reload();

            $note .= "\n" . "txn id: " . $txnId;
            $invoice->changeNote(note: $note, auditMetadata: $auditMetadata);
            if ($invoice instanceof \Sam\Invoice\StackedTax\Domain\Entity\StackedTaxInvoice) {
                $invoice->changeStatusToPaid(auditMetadata: $auditMetadata);
            } else {
                $invoice->toPaid();
            }
            $invoice = $this->createInvoiceTotalsUpdater()->calcAndAssign($invoice, $editorUserId);
            $this->getInvoiceWriteRepository()->saveWithModifier($invoice, $editorUserId);
            log_info(
                'Payment on invoice was successful'
                . composeSuffix(['i' => $invoice->Id, 'invoice#' => $invoice->InvoiceNo, 'txn_id' => $txnId])
            );

            echo json_encode($captureResponse['jsonResponse']);
        } catch (Exception $e) {
            echo json_encode($e->getMessage());
            http_response_code(500);
        }
    }

    public function paypalCreateOrderAction(): void
    {
        $this->createResponsiveLegacyMvc()->disableRendering();

        $data = json_decode(file_get_contents('php://input'), true);
        $cart = $data['cart'];
        header('Content-Type: application/json');
        try {
            $paypal = new Payment_PayPal($this->getSystemAccountId());
            $customData = json_decode(base64_decode($cart[0]['custom']), true);
            $paypal->saveAsPaymentPending($customData['tranCode'], $this->getEditorUserId());
            $orderResponse = $paypal->createOrder($cart);
            echo json_encode($orderResponse['jsonResponse']);
        } catch (Exception $e) {
            echo json_encode($e->getMessage());
            http_response_code(500);
        }
    }
}
