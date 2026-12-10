import { test, expect } from '@playwright/test';

test.skip( ! process.env.SWI_ADMIN_WP, 'requires the pinned admin color fixture' );

const relativeLuminance = ( rgb ) => rgb.match( /[\d.]+/g ).slice( 0, 3 ).reduce( ( light, channel, index ) => {
	const value = Number( channel ) / 255;
	const linear = value <= 0.04045 ? value / 12.92 : ( ( value + 0.055 ) / 1.055 ) ** 2.4;
	return light + linear * [ 0.2126, 0.7152, 0.0722 ][ index ];
}, 0 );

test( 'admin cards and status badges use readable WordPress color pairs', async ( { page } ) => {
	const [ major = 0, minor = 0 ] = ( process.env.SWI_ADMIN_WP ?? '' )
		.split( '.' )
		.map( ( part ) => Number.parseInt( part, 10 ) );
	const withTokens = major > 7 || ( major === 7 && minor >= 2 );
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( 'admin' );
	await page.locator( '#user_pass' ).fill( 'password' );
	await Promise.all( [ page.waitForURL( /\/wp-admin\// ), page.locator( '#wp-submit' ).click() ] );

	const compare = async ( selector, tone, background ) => {
		const node = page.locator( selector ).first();
		await expect( node ).toBeVisible();
		const colors = await node.evaluate( ( el, [ tokenTone, fallback ] ) => {
			const current = getComputedStyle( el );
			const probe = document.createElement( 'span' );
			probe.style.backgroundColor = `var(--wpds-color-background-surface-${ tokenTone }, ${ fallback })`;
			const tone = tokenTone.split( '-weak' )[ 0 ];
			probe.style.color = `var(--wpds-color-foreground-content-${ tone }, #3c434a)`;
			el.append( probe );
			const expected = getComputedStyle( probe );
			const result = { fg: current.color, bg: current.backgroundColor, expectedFg: expected.color, expectedBg: expected.backgroundColor };
			probe.remove();
			return result;
		}, [ tone, background ] );
		expect( colors.fg, selector + ' text' ).toBe( colors.expectedFg );
		expect( colors.bg, selector + ' fill' ).toBe( colors.expectedBg );
		const [ lighter, darker ] = [ relativeLuminance( colors.fg ), relativeLuminance( colors.bg ) ].sort( ( a, b ) => b - a );
		expect( ( lighter + 0.05 ) / ( darker + 0.05 ), selector + ' contrast' ).toBeGreaterThanOrEqual( 4.5 );
	};

	const review = await page.goto( '/wp-admin/tools.php?page=social-webmention-importer&swi_batch=token-probe' );
	expect( review.status() ).toBe( 200 );
	await expect( page.locator( '.swi-card' ) ).toHaveCount( 2 );
	await expect( page.locator( '#swi-admin-css' ) ).toHaveCount( 1 );
	await expect( page.locator( '#wp-theme-css' ) ).toHaveCount( withTokens ? 1 : 0 );
	expect( await page.locator( 'html' ).evaluate( el => !! getComputedStyle( el ).getPropertyValue( '--wpds-color-background-surface-neutral' ).trim() ) ).toBe( withTokens );
	await compare( '.swi-card', 'neutral', '#fff' );
	await compare( '.swi-badge--provider', 'neutral-weak', '#f0f0f1' );
	await compare( '.swi-badge--verified', 'success-weak', '#d5e8d4' );
	await compare( '.swi-warnings', 'warning-weak', '#fcf9e8' );
	await expect( page.getByText( 'Review fixture error', { exact: true } ) ).toBeVisible();

	const results = await page.goto( '/wp-admin/tools.php?page=social-webmention-importer&swi_results=token-probe' );
	expect( results.status() ).toBe( 200 );
	await compare( '.swi-badge--imported', 'success-weak', '#d5e8d4' );
	await compare( '.swi-badge--skipped-duplicate', 'warning-weak', '#fff3cd' );
	await compare( '.swi-badge--failed-fetch', 'error-weak', '#f8d7da' );
} );
