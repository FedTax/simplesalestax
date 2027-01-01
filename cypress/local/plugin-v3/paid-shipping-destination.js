// Only the TaxCloud HTTP boundary is mocked. Orders use WooCommerce CRUD and checkout.
module.exports = ({ task, records, login, getSite }) => describe('INT-1911 paid shipping destination', () => {
  const warning = '.sst-shipping-review';
  const saleCalls = (rows) => rows.filter(({ method, path }) => method === 'POST'
    && (/\/carts(?:\/orders)?$/.test(path) || /\/orders\/refunds\//.test(path) || path === '/tax/verify-address'));
  const save = () => {
    cy.intercept('POST', /\/wp-admin\/(?:post|admin)\.php(?:\?|$)/).as('saveShippingOrder');
    cy.get('#save-order, button.save_order').first().click();
    cy.wait('@saveShippingOrder', { timeout: 60000 }).its('response.statusCode').should('be.oneOf', [200, 302, 303]);
    cy.get('#order_status').should('exist');
  };
  const editStreet = (street) => {
    cy.get('.order_data_column').filter((_, column) => Cypress.$(column).find('#_shipping_address_1').length > 0)
      .find('a.edit_address').click();
    cy.get('#_shipping_address_1').clear().type(street, { parseSpecialCharSequences: false });
  };
  afterEach(() => task('addressVerificationReset'));

  [
    { blocks: false, hpos: false, captured: false },
    { blocks: true, hpos: true, captured: true },
    { blocks: true, hpos: false, captured: false, renewal: true },
    { blocks: false, hpos: true, captured: true, renewal: true },
  ].forEach(({ blocks, hpos, captured, renewal }) => {
    const phase = captured ? 'captured' : 'pending';
    const kind = renewal ? 'renewal' : 'order';
    it(`${kind} ${phase} in ${hpos ? 'HPOS' : 'legacy'} after ${blocks ? 'Blocks' : 'classic'} checkout`, function () {
      const site = getSite();
      if (renewal && !site.subscriptions) this.skip();
      let originalStreet;
      let orderId;
      let initial;
      let offset;
      task('configure', { classicCaptureEditor: !hpos });
      task('addressVerification', { outcome: 'standardized', required: true, blocks }).then(({ productId, address }) => {
        originalStreet = address.address_1;
        cy.clearAllCookies();
        login();
        cy.visit(`/?add-to-cart=${productId}&quantity=1`);
        cy.visit(blocks ? site.checkoutBlock : site.checkoutClassic);
        if (blocks) {
          cy.contains('.wc-block-checkout', address.address_1).should('be.visible');
          cy.get('.wc-block-components-checkout-place-order-button').click();
        } else {
          cy.get('#billing_address_1').should('have.value', address.address_1);
          cy.get('#payment_method_cheque').check({ force: true });
          cy.get('#place_order').click();
        }
      });
      cy.location('pathname', { timeout: 60000 }).should('include', '/order-received/').then((pathname) => {
        const id = Number(pathname.match(/order-received\/(\d+)/)[1]);
        task('paidShippingPayment', { id, capture: captured, renewal: Boolean(renewal) }).then((order) => {
          expect(order.hpos, 'WooCommerce authoritative storage').to.equal(hpos);
          expect(order.paid).to.equal(true);
          orderId = order.id;
          login('admin');
          cy.visit(order.url);
          cy.location('pathname').should('include', hpos ? '/admin.php' : '/post.php');
          task('order', { id: orderId }).then((saved) => {
            expect(saved.packages[0].sst_shipping_ref).to.match(/^v1:/);
            expect(saved.tax).to.be.greaterThan(0);
            expect(saved.shippingReview).to.equal('');
            expect(saved.taxcloudStatus || 'pending').to.equal(phase);
            initial = saved;
          });
        });
      });
      cy.then(() => records().then((rows) => { offset = rows.length; }));
      cy.then(() => editStreet(originalStreet.toUpperCase()));
      save();
      cy.get(warning).should('not.exist');
      editStreet('700 Cypress Tax Test Drive');
      if (!captured) cy.get('#order_status').select('wc-completed', { force: true });
      save();
      cy.get(warning).should('contain.text', captured ? 'changed after TaxCloud capture' : 'capture is on hold');
      cy.reload();
      cy.get(warning).should('be.visible');
      save();
      cy.get(warning).should('be.visible');
      cy.then(() => task('order', { id: orderId })).then((saved) => {
        expect(saved.shippingReview).to.equal(phase);
        expect(saved.taxcloudStatus || 'pending').to.equal(phase);
        expect(saved.reviewNotes).to.have.length(1);
        expect(saved.reviewNotes[0].customerNote).to.equal(false);
        expect(saved.packages).to.deep.equal(initial.packages);
        expect(saved.tax).to.equal(initial.tax);
        expect(saved.total).to.equal(initial.total);
      });
      cy.then(() => task('paidShippingRestUpdate', { id: orderId, street: originalStreet })).should('deep.equal', { status: 200, saved: true });
      cy.reload();
      cy.get(warning).should('not.exist');
      cy.then(() => task('order', { id: orderId })).then((saved) => {
        expect(saved.shippingReview).to.equal('');
        expect(saved.shippingAddress).to.equal(originalStreet);
        expect(saved.reviewNotes).to.have.length(1);
        expect(saved.tax).to.equal(initial.tax);
        expect(saved.total).to.equal(initial.total);
      });
      records().then((rows) => expect(saleCalls(rows.slice(offset)), 'TaxCloud calls since the shipping edit').to.be.empty);
    });
  });
});
