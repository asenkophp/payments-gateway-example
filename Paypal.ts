import ServerContext from 'Pages/Responsive/MyInvoices/View/ServerContext';
import * as SamUtil from "Components/SamUtil";
import {sprintf} from 'sprintf-js';
import { loadScript } from "@paypal/paypal-js";

let sc: ServerContext;

function init(serverContext: ServerContext): void {
    sc = serverContext;

    const paypalButton = document.getElementById('paypal-button-container');
    if (
        !sc.isPaypalEnabled()
        || paypalButton === null
    ) {
        return;
    }

    loadScript({ clientId: sc.getPaypalClientId(), currency: sc.getCurrencyCode() })
        .then((paypal) => {
            // @ts-ignore
            paypal.Buttons({
                style: {
                    label: 'pay',
                    layout: 'horizontal',
                },
                async createOrder() {
                    try {
                        const response = await fetch(sc.getPaypalCreateOrderUrl(), {
                            method: "POST",
                            headers: {
                                "Content-Type": "application/json",
                            },
                            body: JSON.stringify({
                                cart: [
                                    {
                                        amount: sc.getAmount(),
                                        currencyCode: sc.getCurrencyCode(),
                                        itemName: sc.getItemName(),
                                        itemNumber: sc.getItemNumber(),
                                        custom: sc.getCustom(),
                                    },
                                ],
                            }),
                        });

                        const orderData = await response.json();

                        if (orderData.id) {
                            return orderData.id;
                        }
                        const errorDetail = orderData?.details?.[0];
                        const errorMessage = errorDetail
                            ? `${errorDetail.issue} ${errorDetail.description} (${orderData.debug_id})`
                            : 'Order is not created. ' + JSON.stringify(orderData);

                        throw new Error(errorMessage);
                    } catch (error) {
                        showPaypalError(error.message);
                        console.error(error);
                    }
                },
                async onApprove(data, actions) {
                    try {
                        const url = sprintf(sc.getPaypalCaptureOrderUrl(), data.orderID);
                        const response = await fetch(url, {
                            method: "POST",
                            headers: {
                                "Content-Type": "application/json",
                            },
                        });

                        const orderData = await response.json();
                        const errorDetail = orderData?.details?.[0];

                        if (errorDetail?.issue === "INSTRUMENT_DECLINED") {
                            return actions.restart();
                        } else if (errorDetail) {
                            throw new Error(`${errorDetail.description} (${orderData.debug_id})`);
                        } else if (!orderData.purchase_units) {
                            throw new Error(JSON.stringify(orderData));
                        } else {
                            console.log(
                                "Capture result",
                                orderData,
                                JSON.stringify(orderData, null, 2)
                            );
                            SamUtil.Window.redirect(sc.getMyInvoicesUrl());
                        }
                    } catch (error) {
                        showPaypalError(error.message);
                        console.error(error);
                    }
                },
                onError: function (error) {
                    showPaypalError(error.message as string);
                    console.log('Error: ', error);
                },
                onCancel: function (data) {
                    showPaypalError('Order cancelled by user');
                    console.log('Order cancelled by user', data);
                },
            }).render('#paypal-button-container');
        })
        .catch((error) => {
            showPaypalError('Failed to load the PayPal JS SDK script, please check that the correct ID and secret are used.');
            console.error("failed to load the PayPal JS SDK script", error);
        });
}

function showPaypalError(errorMessage: string): void {
    const paypalErrorMessage = document.getElementById('paypal-error-message');
    if (paypalErrorMessage !== null) {
        paypalErrorMessage.innerText = 'Paypal error: ' + errorMessage;
    }
}

export {init};
