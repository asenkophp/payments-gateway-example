<?php

namespace Sam\PaymentGateway\Gateway\Nmi\Customer\Create;

use Sam\Core\Constants;
use Sam\Installation\Config\Repository\ConfigRepositoryAwareTrait;
use Sam\PaymentGateway\Gateway\Nmi\Common\PaymentApi\NmiPaymentApiProcessor;
use Sam\PaymentGateway\Gateway\Nmi\Common\QueryApi\NmiQueryApiProcessor;
use Sam\PaymentGateway\Gateway\Nmi\Customer\Internal\CustomerInfo\CustomerInfoUpdater;
use Sam\PaymentGateway\Gateway\Nmi\Customer\Create\Internal\Load\DataProvider;
use Sam\PaymentGateway\Gateway\Nmi\Customer\Create\NmiCustomerCreateInput as Input;
use Sam\PaymentGateway\Gateway\Nmi\Customer\Create\NmiCustomerCreateResult as Result;
use Sam\PaymentGateway\Gateway\Nmi\Customer\Internal\CustomerInfo\CustomerInfoInput;
use Sam\PaymentGateway\Internal\Environment;
use Sam\User\Load\Exception\CouldNotFindUser;

/**
 * Class NmiCustomerCreator
 */
class NmiCustomerCreator
{
    use ConfigRepositoryAwareTrait;

    public function __construct(
        private readonly CustomerInfoUpdater $customerInfoUpdater,
        private readonly DataProvider $dataProvider,
        private readonly NmiPaymentApiProcessor $nmiPaymentApiProcessor,
        private readonly NmiQueryApiProcessor $nmiQueryApiProcessor
    ) {
    }


    public function create(Input $input): Result
    {
        $result = new Result();
        $dataProvider = $this->dataProvider;
        $isFound = $dataProvider->existUser($input->userId, $input->isReadOnlyDb);
        if (!$isFound) {
            throw CouldNotFindUser::withId($input->userId);
        }

        if (!$input->paymentToken) {
            return $result->addError(Result::ERR_PAYMENT_TOKEN_DOESNT_EXIST);
        }
        $user = $dataProvider->loadUser($input->userId, $input->isReadOnlyDb);

        $encryptedSecurityKey = $dataProvider->getEncryptedSecurityKey($input->accountId);
        $securityKey = $dataProvider->decryptValue($encryptedSecurityKey);
        $paymentApiRequestParams = [
            Constants\BillingNmi::PAYMENT_API_SECURITY_KEY => $securityKey,
            Constants\BillingNmi::PAYMENT_API_EMAIL => $user->Email,
            Constants\BillingNmi::PAYMENT_API_FIRSTNAME => $input->firstName,
            Constants\BillingNmi::PAYMENT_API_LASTNAME => $input->lastName,
            Constants\BillingNmi::PAYMENT_API_ADDRESS => $input->address,
            Constants\BillingNmi::PAYMENT_API_COUNTRY => $input->country,
            Constants\BillingNmi::PAYMENT_API_CITY => $input->city,
            Constants\BillingNmi::PAYMENT_API_ZIP => $input->zip,
            Constants\BillingNmi::PAYMENT_API_STATE => $input->state,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_FIRSTNAME => $input->shippingFirstName,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_LASTNAME => $input->shippingLastName,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_ADDRESS => $input->shippingAddress,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_COUNTRY => $input->shippingCountry,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_CITY => $input->shippingCity,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_ZIP => $input->shippingZip,
            Constants\BillingNmi::PAYMENT_API_SHIPPING_STATE => $input->shippingState,
            Constants\BillingNmi::PAYMENT_API_PAYMENT_TOKEN => $input->paymentToken,
            Constants\BillingNmi::PAYMENT_API_TRANSACTION_TYPE => Constants\BillingNmi::PAYMENT_API_TRANSACTION_TYPE_VALIDATE,
            Constants\BillingNmi::PAYMENT_API_CUSTOMER_VAULT_ACTION => Constants\BillingNmi::PAYMENT_API_CREATE_CUSTOMER_VAULT,
        ];

        if ($input->environment === Environment::TEST) {
            $paymentApiRequestParams[Constants\BillingNmi::PAYMENT_API_TEST_MODE] = 'enabled';
        }

        $paymentApiResult = $this->nmiPaymentApiProcessor->process($paymentApiRequestParams);
        if ($paymentApiResult->hasError()) {
            return $result->addError(Result::ERR_CREATE_CUSTOMER_VAULT, $paymentApiResult->getErrorReport());
        }
        $queryApiRequestParams = [
            Constants\BillingNmi::PAYMENT_API_SECURITY_KEY => $securityKey,
            Constants\BillingNmi::QUERY_API_TRANSACTION_ID => $paymentApiResult->getTransactionId(),
        ];
        $queryApiResult = $this->nmiQueryApiProcessor->process($queryApiRequestParams);
        if ($queryApiResult->hasError()) {
            return $result->addSuccess(Result::ERR_CREATE_CUSTOMER_VAULT, $queryApiResult->errorMessage());
        }
        $ccInfoInput = new CustomerInfoInput(
            userId: $input->userId,
            customerVaultId: $paymentApiResult->getCustomerVaultId(),
            ccNumber: $queryApiResult->getCcNumber(),
            ccHash: $queryApiResult->getCcHash(),
            ccType: $queryApiResult->getCcType(),
            ccExpDate: $queryApiResult->getCcExpDate(),
            editorUserId: $input->editorUserId,
            isReadOnlyDb: $input->isReadOnlyDb
        );
        $this->customerInfoUpdater->update($ccInfoInput);
        return $result->addSuccess(Result::OK_SUCCESS);
    }
}
