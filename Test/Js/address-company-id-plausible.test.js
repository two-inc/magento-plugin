/**
 * Copyright © Two.inc All rights reserved.
 * See COPYING.txt for license details.
 *
 * TWO-27751. A quote address can carry the company NAME in its `company_id`
 * attribute, left there by a saved address or another checkout extension. The
 * renderer read it straight into the company identity, and the order intent
 * then sent the name as the organisation number. `readAddressFields()` is the
 * one read path both `updateShippingAddress()` and `updateBillingAddress()`
 * take, so the table below pins it there: a value that cannot be an
 * organisation number reads as no number at all, and every registry format
 * the plugin serves still passes.
 */

'use strict';

const { loadAmdModule, defaultMocks, quoteAddressValue } = require('./amd-harness');

const RENDERER = 'view/frontend/web/js/view/payment/method-renderer/gateway_method.js';
const IDENTITY = 'view/frontend/web/js/model/company-identity.js';

/** A quote address, keyed like the quote's billing address so it is one address. */
function addressWith(companyName, companyId) {
    return quoteAddressValue({
        company: companyName,
        customAttributes: [
            { attribute_code: 'company_name', value: companyName },
            { attribute_code: 'company_id', value: companyId }
        ]
    });
}

/**
 * The renderer over real identities, one per panel, with order intent
 * recorded rather than sent.
 */
function load() {
    const globals = { document: document, window: window };
    const createIdentity = loadAmdModule(IDENTITY, {}, globals);
    const shippingIdentity = createIdentity();
    const billingIdentity = createIdentity();
    const billing = {
        identity: function () { return billingIdentity; },
        isManualEntry: function () { return false; }
    };
    const capture = {
        identity: shippingIdentity,
        shipping: {
            identity: function () { return shippingIdentity; },
            config: function () { return null; },
            subscribeMount: function () {},
            countryCode: function () { return ''; },
            isManualEntry: function () { return false; }
        },
        billing: billing,
        billingRoleIdentity: function () { return billingIdentity; },
        billingRoleComponent: function () { return billing; },
        refreshMount: function () {}
    };
    const renderer = loadAmdModule(RENDERER, Object.assign({}, defaultMocks(), {
        'Two_Gateway/js/model/company-capture': capture
    }), globals);
    renderer.getCode = function () { return 'two_payment'; };
    const intents = [];
    renderer.startOrderIntentFor = function (companyName, companyId) {
        intents.push([companyName, companyId]);
    };
    return { renderer, shippingIdentity, billingIdentity, intents };
}

describe('TWO-27751: a company name stored as the address company_id never reaches order intent', () => {
    const NAME = 'Bakkerij de Vries B.V.';

    test('updateShippingAddress with the name in company_id starts no order intent and writes no number', () => {
        const { renderer, shippingIdentity, intents } = load();

        renderer.updateShippingAddress(addressWith(NAME, NAME));

        expect(intents).toEqual([]);
        expect(shippingIdentity.companyId()).toBe('');
    });

    test('updateBillingAddress with the name in company_id writes no number into the billing identity', () => {
        const { renderer, billingIdentity } = load();

        renderer.updateBillingAddress(addressWith(NAME, NAME));

        expect(billingIdentity.companyId()).toBe('');
    });

    test('a companyData change with the name as its number starts no order intent and writes no number', () => {
        const { renderer, shippingIdentity, intents } = load();

        renderer.applyCompanyData({ companyName: NAME, companyId: NAME }, { authoritative: true });

        expect(intents).toEqual([]);
        expect(shippingIdentity.companyId()).toBe('');
    });

    test('control: a valid KVK on the same path still seeds the identity and starts order intent', () => {
        const { renderer, shippingIdentity, intents } = load();

        renderer.updateShippingAddress(addressWith(NAME, '12345678'));

        expect(intents).toEqual([[NAME, '12345678']]);
        expect(shippingIdentity.companyId()).toBe('12345678');
    });
});

describe('readAddressFields keeps only a plausible company number (TWO-27751)', () => {
    const { renderer } = load();

    test.each([
        ['Bakkerij de Vries B.V.', 'Bakkerij de Vries B.V.', '', 'the company name stored as the number is dropped'],
        ['Bakkerij de Vries B.V.', ' bakkerij DE VRIES b.v. ', '', 'the name is dropped whatever its case and spacing'],
        ['Studio 7 B.V.', 'Studio 7 B.V.', '', 'a name holding a digit is still dropped when it is the name'],
        ['Acme', 'Acme Holding', '', 'a value with no digit is dropped'],
        ['Bakkerij de Vries B.V.', '12345678', '12345678', 'a Dutch 8-digit number is kept'],
        ['Fjord AS', '123456789', '123456789', 'a Norwegian 9-digit number is kept'],
        ['Skog AB', '556677-8899', '556677-8899', 'a Swedish number with a dash is kept'],
        ['Highland Ltd', 'SC123456', 'SC123456', 'a GB alphanumeric number is kept'],
        ['Muster GmbH', 'HRB 12345', 'HRB 12345', 'a German register number is kept'],
        ['Acme', 'TWO:abc-def', 'TWO:abc-def', 'an internal TWO: reference is kept'],
        ['Acme', '', '', 'an empty number stays empty'],
        ['', '12345678', '12345678', 'a number with no name beside it is kept']
    ])('name %p, stored id %p reads as %p (%s)', (companyName, storedId, expectedId, why) => {
        const fields = renderer.readAddressFields(addressWith(companyName, storedId));

        expect([why, fields.companyId]).toEqual([why, expectedId]);
    });
});
