import * as Constants from "Constants";
import * as InvoicePaymentEdit3dsVerifyDialogConstants from 'Constants/Admin/InvoicePaymentEdit3dsVerifyDialogConstants';
import {Alerts} from "Components/Notify";
import * as SamUtil from "Components/SamUtil";

interface ThreeDsJsResponseInterface {
    cavv: string,
    xid: string,
    eci: string,
    cardHolderAuth: string,
    threeDsVersion: string,
    directoryServerId: string,
    cardHolderInfo: string,
}

interface ThreeDsJsErrorResponseInterface {
    refId: string,
    message: string,
    type: string,
    error: object,
}

interface ThreeDsJsFailureResponseInterface {
    code: string,
    message: string,
}

let publicKey: string;
let publicKey3ds: string;
let formId: string;
let ccToken: string;
let vaultId: string;
let amount: number;
let currency: string;
let firstName: string;
let lastName: string;
let submitFn: () => void;
let returnUrl: string;
let threeDSMountPointId = InvoicePaymentEdit3dsVerifyDialogConstants.CID_NMI_3DS_MOUNTING_POINT;


function init(
    nmiToken: string,
    nmiVaultId: string,
    chargeAmount: number,
    chargeCurrency: string,
    chargeFirstName: string,
    chargeLastName: string,
    parentFormId: string,
    nmiPublicKey: string,
    nmiPublicKey3ds: string,
    onSubmit: () => void,
    backUrl = '',
): void {
    publicKey = nmiPublicKey;
    publicKey3ds = nmiPublicKey3ds;
    formId = parentFormId;
    ccToken = nmiToken;
    vaultId = nmiVaultId;
    amount = chargeAmount;
    currency = chargeCurrency;
    firstName = chargeFirstName;
    lastName = chargeLastName;
    submitFn = onSubmit;
    returnUrl = backUrl;
    init3dsJs();
}

function loadScriptSequentially(scriptUrls: string[], callback: (() => void) | null = null, currentIndex = 0) {
    if (currentIndex >= scriptUrls.length) {
        if (callback) callback();
        return;
    }

    const script = document.createElement('script');
    script.src = scriptUrls[currentIndex];

    if (scriptUrls[currentIndex].includes('Collect.js')) {
        script.setAttribute('data-tokenization-key', publicKey);
    }

    script.async = true;

    script.addEventListener('load', () => {
        loadScriptSequentially(scriptUrls, callback, currentIndex + 1);
    });

    script.addEventListener('error', () => {
        console.error(`Failed to load script: ${scriptUrls[currentIndex]}`);
        loadScriptSequentially(scriptUrls, callback, currentIndex + 1);
    });

    const cspNonce = document.getElementById('csp-nonce')?.getAttribute('content');
    if (!cspNonce) {
        throw new Error('SCP nounce not found');
    }
    script.setAttribute('nonce', cspNonce);
    const form = document.querySelector('#' + formId)!;
    form.appendChild(script);
}

function init3dsJs(): void {
    const scriptsToLoad = [
        'https://secure.networkmerchants.com/js/v1/Gateway.js'
    ];

    loadScriptSequentially(scriptsToLoad, function () {
        let options = {
            amount: amount,
            currency: currency,
            firstName: firstName,
            lastName: lastName,
        }
        if (ccToken) {
            options['paymentToken'] = ccToken;
        } else {
            options['customerVaultId'] = vaultId;
        }

        console.log('Options', options);
        // @ts-ignore
        const gateway = window.Gateway.create(publicKey3ds);
        const threeDS = gateway.get3DSecure();
        const threeDSecureInterface = threeDS.createUI(options);

        threeDSecureInterface.start('#' + threeDSMountPointId);
        threeDSecureInterface.on('challenge', function (e: ThreeDsJsResponseInterface) {
            console.log('3DS Challenged', e);
        });

        threeDSecureInterface.on('complete', function (e: ThreeDsJsResponseInterface) {
            console.log('3DS complete', e);

            if (
                !e.cavv
                || e.cardHolderAuth !== 'verified'
            ) {
                redirectWithMessage('Not Authenticated/Account Not Verified; Transaction denied');
                return;
            }

            const paymentTokenInput = document.createElement('input');
            paymentTokenInput.type = 'hidden';
            paymentTokenInput.name = Constants.UrlParam.NMI_PAYMENT_TOKEN;
            paymentTokenInput.value = ccToken;

            const cavvInput = document.createElement('input');
            cavvInput.type = 'hidden';
            cavvInput.name = Constants.UrlParam.NMI_CAVV;
            cavvInput.value = e.cavv;

            const form = document.querySelector('#' + formId)!;
            form.appendChild(paymentTokenInput);
            form.appendChild(cavvInput);
            submitFn();
        });

        threeDSecureInterface.on('failure', function (e: ThreeDsJsFailureResponseInterface) {
            console.log('3DS failure', e);
            redirectWithMessage(e.message);
        });

        threeDSecureInterface.on('error', function (e: ThreeDsJsErrorResponseInterface) {
            console.log('error', e);
            redirectWithMessage(e.message);
        });

        gateway.on('error', function (e: ThreeDsJsErrorResponseInterface) {
            console.log('gateway error', e);
            redirectWithMessage(e.message);
        })
    });
}

function redirectWithMessage(message: string): void {
    const alerts = new Alerts();
    alerts.show(message);
    const url = new URL(returnUrl ? returnUrl : window.location.href);
    SamUtil.Window.redirect(url.toString());
}

export {
    init,
};
