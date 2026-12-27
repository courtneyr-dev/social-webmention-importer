// Uses the Social responses panel in a real browser: saves a draft, reloads, pastes an address the
// plugin refuses to fetch, and checks that Preview opens the review screen for that post.
//
// Usage: node tests/minimum-editor.mjs <site address>
// Run by tests/minimum-editor.sh against the oldest supported WordPress.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

// require() reads NODE_PATH, so this repository needs no package.json for one test.
const { chromium } = createRequire( import.meta.url )( 'playwright' );

const site = process.argv[ 2 ];
const refused = 'http://127.0.0.1/response';
const browser = await chromium.launch();
const errors = [];
try {
	const page = await browser.newPage( { viewport: { width: 1440, height: 1200 } } );
	page.setDefaultTimeout( 15_000 );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );

	const addresses = page.getByLabel( 'Response URLs' );
	const preview = page.getByRole( 'button', { name: 'Preview responses' } );
	const openPanel = async ( path ) => {
		await page.goto( site + path );
		await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId() );
		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).__unstableIsEditorReady() );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' )
		);
		const toggle = page.getByRole( 'button', { name: 'Social responses', exact: true } );
		await toggle.waitFor();
		if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await toggle.click();
		}
		await addresses.fill( refused );
	};

	await openPanel( '/wp-admin/post-new.php' );
	assert.equal( await preview.isDisabled(), true, 'Preview is off until the post is saved' );

	const post = await page.evaluate( async () => {
		const { dispatch, select } = window.wp.data;
		dispatch( 'core/editor' ).editPost( { title: 'Oldest WordPress' } );
		dispatch( 'core/block-editor' ).insertBlocks(
			window.wp.blocks.createBlock( 'core/paragraph', { content: 'A sentence.' } )
		);
		await Promise.race( [
			dispatch( 'core/editor' ).savePost(),
			new Promise( ( resolve, reject ) =>
				setTimeout( () => reject( new Error( 'The post took over 30 seconds to save' ) ), 30_000 )
			),
		] );
		return {
			saved: select( 'core/editor' ).didPostSaveRequestSucceed(),
			id: select( 'core/editor' ).getCurrentPostId(),
		};
	} );
	assert.equal( post.saved, true, 'The post did not save' );

	await openPanel( `/wp-admin/post.php?post=${ post.id }&action=edit` );
	const blocks = await page.evaluate( () =>
		window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( { name, isValid } ) => ( { name, isValid } ) )
	);
	assert.deepEqual( blocks, [ { name: 'core/paragraph', isValid: true } ] );
	assert.deepEqual( errors, [], 'JavaScript errors in the editor' );

	await preview.click();
	await page.waitForURL( /page=social-webmention-importer&swi_batch=/ );
	const review = await page.locator( '#wpbody-content' ).innerText();
	assert.match( review, /Oldest WordPress/, 'The review screen names the post' );
	assert.ok( review.includes( refused ), 'The review screen lists the pasted address' );
} catch ( error ) {
	console.error( error.message, '\nJavaScript errors in the editor:', errors );
	process.exitCode = 1;
} finally {
	await browser.close();
}
