import { test, expect } from '@playwright/test';

test.skip( ! process.env.SWI_ADMIN_WP, 'requires the pinned importer retry fixture' );

test( 'retry a single source from the keyboard and preserve the rest of the review', async ( { page } ) => {
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( 'admin' );
	await page.locator( '#user_pass' ).fill( 'password' );
	await Promise.all( [ page.waitForURL( /\/wp-admin\// ), page.locator( '#wp-submit' ).click() ] );
	await page.goto( '/wp-admin/tools.php?page=social-webmention-importer&swi_batch=retry-probe' );

	const rows = page.locator( '.swi-card' );
	await expect( rows ).toHaveCount( 3 );
	const existing = rows.nth( 0 );
	const retry = rows.nth( 1 );
	const error = retry.getByRole( 'alert' );
	const source = retry.getByRole( 'textbox', { name: 'Source URL' } );
	const button = retry.getByRole( 'button', { name: 'Preview again' } );
	const author = existing.getByLabel( /Author name/ );
	await expect( error ).toHaveText( 'Review fixture error' );
	await expect( error ).toBeFocused();
	await page.keyboard.press( 'Tab' );
	await expect( source ).toBeFocused();
	await expect( source ).toHaveValue( 'bad source URL' );
	await expect( source ).toHaveAccessibleDescription( 'Review fixture error' );
	await author.fill( 'Edited existing author' );
	const selected = existing.getByRole( 'checkbox', { name: 'Import this response' } );
	const otherSource = rows.nth( 2 ).getByRole( 'textbox', { name: 'Source URL' } );
	const otherDraft = 'https://example.org/?a=1&amp;b=2&quote="x"&encoded=%26';
	await expect( selected ).toBeChecked();

	await otherSource.fill( otherDraft );
	const [ updateRequest ] = await Promise.all( [
		page.waitForRequest( ( request ) => request.method() === 'POST' && request.url().endsWith( '/admin-post.php' ) ),
		otherSource.press( 'Enter' ),
	] );
	const updateFields = new URLSearchParams( updateRequest.postData() );
	await expect.soft( updateFields.has( 'swi_update_preview' ), 'Enter uses Update preview' ).toBeTruthy();
	await expect.soft( updateFields.has( 'swi_retry_preview' ), 'Enter does not retry a different row' ).toBeFalsy();
	await expect.soft( otherSource, 'Update preview restores the second URL draft' ).toHaveValue( otherDraft );
	await otherSource.fill( otherDraft );

	await source.fill( 'still invalid' );
	await source.press( 'Tab' );
	await expect( button ).toBeFocused();
	await button.press( 'Enter' );
	await expect( error ).toBeFocused();
	await expect( source ).toHaveValue( 'still invalid' );
	await expect( author ).toHaveValue( 'Edited existing author' );
	await expect.soft( otherSource, 'A failed retry preserves other URL drafts' ).toHaveValue( otherDraft );
	await otherSource.fill( otherDraft );

	await page.locator( '#swi-queue-state' ).selectOption( 'unavailable' );
	await source.fill( 'https://93.184.216.34/swi-recovered' );
	await source.press( 'Tab' );
	await expect( button ).toBeFocused();
	await button.press( 'Enter' );
	await expect( retry ).toBeFocused();
	await expect( retry.locator( 'legend' ) ).toContainText( 'swi-recovered' );
	await expect( retry.getByText( 'Links to this post — verified Webmention' ) ).toBeVisible();
	await expect( retry.getByRole( 'checkbox', { name: 'Import this response' } ) ).not.toBeChecked();
	await expect( author ).toHaveValue( 'Edited existing author' );
	await expect.soft( selected, 'A retry preserves checked rows hidden by the filter' ).toBeChecked();
	await expect.soft( otherSource, 'A successful retry preserves other URL drafts' ).toHaveValue( otherDraft );
	await expect( page.locator( '#swi-queue-state' ) ).toHaveValue( '' );
} );
