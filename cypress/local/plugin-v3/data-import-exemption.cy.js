// Browser -> WooCommerce admin -> TaxCloud capture, with only TaxCloud HTTP mocked.
describe('DEV-10762 Data Import exemption capture', () => {
  const fixture = Cypress.env('pluginV3Mode') === 'fixture';
  const task = (action, data = {}) => cy.task('pluginV3', { action, ...data }, { log: false });
  let site;
  let recordOffset;

  before(function () {
    if (!fixture) this.skip();
    task('begin').then((info) => {
      site = info;
      Cypress.env('pluginV3Run', info.run);
    });
  });

  beforeEach(() => {
    task('configure', { dataMover: true, manualCaptureOnly: true, failure: false });
    cy.session([Cypress.env('pluginV3Run'), 'exemption-admin'], () => {
      cy.visit('/wp-login.php');
      cy.setCookie('sst_e2e_run', site.run);
      if (site.localwp) {
        cy.visit('/wp-admin/?localwp_auto_login=1');
      } else {
        cy.request({
          method: 'POST', url: '/wp-login.php', form: true, log: false,
          body: { log: 'admin', pwd: 'password', 'wp-submit': 'Log In', testcookie: '1' },
        });
      }
      cy.getAllCookies().should((cookies) => {
        expect(cookies.some((cookie) => cookie.name.startsWith('wordpress_logged_in_'))).to.equal(true);
      });
    });
    cy.setCookie('sst_e2e_run', site.run);
    task('records').then((rows) => { recordOffset = rows.length; });
    cy.intercept('POST', '/wp-admin/admin-ajax.php', (request) => {
      if (String(request.body).includes('action=sst_capture_order')) request.alias = 'capture';
    });
  });

  afterEach(() => task('configure', { dataMover: false, manualCaptureOnly: false, failure: false }));
  after(() => { if (fixture) task('end'); });

  const capture = (success) => {
    cy.contains('button', 'Capture in TaxCloud').should('be.enabled').click();
    cy.wait('@capture').then(({ response }) => {
      expect(response.body.success, response.body.data.message).to.equal(success);
    });
  };

  for (const selection of ['order', 'package']) {
    it(`uploads the Illinois resale certificate saved on the ${selection} and preserves zero tax`, () => {
      task('dataImportExemptionOrder', { selection }).then(({ id, url, certificateId }) => {
        cy.visit(url);
        cy.get('.sst-taxcloud-status').should('have.text', 'Pending');
        capture(true);
        cy.get('.sst-taxcloud-status').should('have.text', 'Captured');
        cy.get('.sst-capture-result').should('contain.text', 'Order captured in TaxCloud.');
        cy.reload();
        cy.get('.sst-taxcloud-status').should('have.text', 'Captured');
        cy.get('.sst-capture-order').should('not.exist');
        task('records').then((rows) => {
          const uploads = rows.slice(recordOffset).filter((row) => row.method === 'POST' && /\/connections\/:connection\/orders$/.test(row.path));
          expect(uploads).to.have.length(1);
          const { request, response, connectionProfile } = uploads[0];
          expect(connectionProfile).to.equal('dataImport');
          expect(request.orderId).to.equal(`cy-v3-${site.run.slice(0, 8)}-${id}_0`);
          expect(request.destination.state).to.equal('IL');
          expect(request.exemption).to.deep.equal({ exemptionId: certificateId, isExempt: true });
          expect(response.exemption).to.deep.equal(request.exemption);
          expect(request.lineItems.every((line) => line.tax.amount === 0)).to.equal(true);
        });
        task('order', { id }).then((order) => {
          expect(order.taxcloudStatus).to.equal('captured');
          expect(order.tax).to.equal(0);
          expect(order.total).to.equal(100);
        });
      });
    });
  }

  it('keeps a zero-tax order without a selected certificate free of an exemption claim', () => {
    task('dataImportExemptionOrder', { selection: 'none' }).then(({ url }) => {
      cy.visit(url);
      capture(true);
      task('records').then((rows) => {
        const uploads = rows.slice(recordOffset).filter((row) => row.method === 'POST' && /\/connections\/:connection\/orders$/.test(row.path));
        expect(uploads).to.have.length(1);
        expect(uploads[0].request).not.to.have.property('exemption');
      });
    });
  });

  for (const failure of ['missing-exemption', 'taxed-exemption']) {
    it(`reports ${failure} and retries without creating another remote order`, () => {
      task('dataImportExemptionOrder').then(({ id, url }) => {
        task('configure', { failure });
        cy.visit(url);
        capture(false);
        cy.get('.sst-taxcloud-status').should('have.text', 'Pending');
        cy.get('.sst-capture-result').should('contain.text', 'could not be matched');
        cy.reload();
        cy.get('.sst-taxcloud-status').should('have.text', 'Pending');
        capture(false);
        task('records').then((rows) => {
          const changes = rows.slice(recordOffset);
          expect(changes.filter((row) => row.method === 'POST' && /\/connections\/:connection\/orders$/.test(row.path))).to.have.length(1);
          expect(changes.filter((row) => row.method === 'GET' && /\/orders\//.test(row.path)).map((row) => row.status)).to.deep.equal([404, 200]);
        });
        task('order', { id }).then((order) => {
          expect(['', 'pending']).to.include(order.taxcloudStatus);
          expect(order.tax).to.equal(0);
        });
      });
    });
  }
});
