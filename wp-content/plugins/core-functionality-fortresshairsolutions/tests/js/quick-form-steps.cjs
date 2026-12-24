/** Browser-only fixtures: no WordPress writes or real form submissions. */
const assert = require( 'node:assert/strict' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright' );

const fixture = `<!doctype html><html><head><style>[hidden]{display:none!important}</style></head><body>
<div class="pwire-quick-form">
  <div id="errors" hidden></div><div id="status" hidden></div>
  <form class="pwire-quick-form__form" data-rest-url="/submit" data-errors-id="errors" data-status-id="status" data-confirmation-message="Thanks">
    <input type="hidden" name="pwire_loaded_at"><input type="hidden" name="pwire_delta_ms">
    <span data-pwire-step-break hidden></span>
    <div class="pwire-quick-form__field"><label>Name <input class="pwire-quick-form__input" name="name" type="text" required></label></div>
    <span data-pwire-step-break hidden></span><span data-pwire-step-break hidden></span>
    <div class="pwire-quick-form__field"><label>Email <input class="pwire-quick-form__input" name="email" type="email" required></label></div>
    <span data-pwire-step-break hidden></span>
    <div class="pwire-quick-form__actions"><button type="button" data-pwire-back hidden>Back</button><button type="button" data-pwire-next hidden>Next</button><button type="submit" class="pwire-quick-form__button">Send</button></div>
  </form>
</div>
<form id="single" class="pwire-quick-form__form" data-rest-url="/submit"><div class="pwire-quick-form__field"><input class="pwire-quick-form__input" name="single" type="text"></div><button type="button" data-pwire-next hidden>Next</button><button type="button" data-pwire-back hidden>Back</button><button type="submit" class="pwire-quick-form__button">Send</button></form>
</body></html>`;

( async () => {
	const browser = await chromium.launch( { headless: true } );
	try {
		for ( const directory of [ 'src', 'build' ] ) {
			const page = await browser.newPage();
			const pageErrors = [];
			page.on( 'pageerror', ( error ) => pageErrors.push( error.message ) );
			await page.route( 'https://example.test/**', ( route ) => route.fulfill( { contentType: 'text/html', body: fixture } ) );
			await page.goto( 'https://example.test/form' );
			const form = page.locator( '.pwire-quick-form form' );
			const name = form.locator( '[name="name"]' );
			const email = form.locator( '[name="email"]' );
			assert.equal( await name.isVisible(), true );
			assert.equal( await email.isVisible(), true );
			assert.equal( await form.locator( '[type="submit"]' ).isVisible(), true );
			assert.equal( await form.locator( '[data-pwire-next]' ).isVisible(), false );

			await page.evaluate( () => {
				window.calls = 0;
				window.trackCalls = 0;
				window.zaraz = { track: async () => { ++window.trackCalls; } };
				window.fetch = async () => {
					++window.calls;
					return { ok: true, json: async () => window.calls === 1
						? { success: false, errors: { name: 'Please check this name.' } }
						: { success: true, is_spam: false } };
				};
			} );
			const script = path.resolve( __dirname, '../../includes/native-blocks', directory, 'quick-form/view.js' );
			for ( const missing of [ '[data-pwire-back]', '[data-pwire-next]', '[type="submit"]' ] ) {
				const partial = await browser.newPage();
				partial.on( 'pageerror', ( error ) => pageErrors.push( error.message ) );
				await partial.setContent( fixture );
				const partialForm = partial.locator( '.pwire-quick-form form' );
				await partialForm.locator( missing ).evaluate( ( element ) => element.remove() );
				await partial.addScriptTag( { path: script } );
				assert.equal( await partialForm.getAttribute( 'data-pwire-enhanced' ), '1' );
				assert.equal( await partialForm.locator( '.pwire-quick-form__input:visible' ).count(), 2 );
				assert.equal( await partialForm.locator( '.pwire-quick-form__progress' ).count(), 0 );
				await partial.close();
			}
			await page.addScriptTag( { path: script } );
			assert.equal( await form.locator( '.pwire-quick-form__progress' ).textContent(), 'Step 1 of 2' );
			assert.equal( await email.isVisible(), false );
			assert.equal( await form.locator( '[type="submit"]' ).isVisible(), false );
			assert.equal( await page.locator( '#single [type="submit"]' ).isVisible(), true );
			assert.equal( await page.locator( '#single .pwire-quick-form__progress' ).count(), 0 );
			await form.locator( '[data-pwire-next]' ).click();
			assert.equal( await name.getAttribute( 'aria-invalid' ), 'true' );
			await page.waitForFunction( () => document.activeElement?.name === 'name' );
			await name.fill( 'Example' );
			await name.press( 'Enter' );
			assert.equal( await form.locator( '.pwire-quick-form__progress' ).textContent(), 'Step 2 of 2' );
			assert.equal( await email.isVisible(), true );
			await form.locator( '[data-pwire-back]' ).click();
			assert.equal( await name.inputValue(), 'Example' );
			await form.locator( '[data-pwire-next]' ).click();
			await email.fill( 'test@example.invalid' );
			await form.locator( '[type="submit"]' ).click();
			await page.waitForFunction( () => window.calls === 1 );
			assert.equal( await name.isVisible(), true );
			assert.equal( await form.locator( '.pwire-quick-form__progress' ).textContent(), 'Step 1 of 2' );
			await form.locator( '[data-pwire-next]' ).click();
			assert.equal( await email.inputValue(), 'test@example.invalid' );
			await form.locator( '[type="submit"]' ).click();
			await page.waitForFunction( () => window.calls === 2 && window.trackCalls === 1 );
			assert.equal( await form.isVisible(), false );
			assert.equal( await page.locator( '#status' ).textContent(), 'Thanks' );
			assert.deepEqual( pageErrors, [] );
			await page.close();
			console.log( `${ directory }: step navigation, validation, recovery and no-JS fallback passed` );
		}
	} finally {
		await browser.close();
	}
} )().catch( ( error ) => { console.error( error ); process.exitCode = 1; } );
