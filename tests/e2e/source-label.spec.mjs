// The plugin's rendered output on a default theme (SWI_E2E_THEME, with its
// style variations in SWI_E2E_VARIATIONS): only its own classes, only theme
// paint, the theme's type scale, and readable contrast over the background
// that is actually painted behind it.
import { test, expect } from '@playwright/test';

const fixture = ( () => {
	const raw = process.env.SWI_E2E_FIXTURE;
	if ( ! raw ) {
		throw new Error( 'SWI_E2E_FIXTURE is not set; run tests/e2e/seed.php first.' );
	}
	const parsed = JSON.parse( raw );
	for ( const key of [ 'url', 'linkedin', 'x', 'plain' ] ) {
		if ( ! parsed[ key ] ) {
			throw new Error( `SWI_E2E_FIXTURE has no ${ key }.` );
		}
	}
	return parsed;
} )();
const PATH = new URL( fixture.url ).pathname;
const IMPORTED = {
	linkedin: { network: 'LinkedIn', source: 'https://www.linkedin.com/feed/update/urn:li:activity:1/' },
	x: { network: 'X', source: 'https://x.com/example/status/1' },
};
const THEME = process.env.SWI_E2E_THEME;
if ( ! THEME ) {
	throw new Error( 'SWI_E2E_THEME is not set.' );
}
const VARIATIONS = ( process.env.SWI_E2E_VARIATIONS || '' ).split( ',' ).map( ( v ) => v.trim() ).filter( Boolean );
if ( ! VARIATIONS.length ) {
	throw new Error( `SWI_E2E_VARIATIONS lists no style variations for ${ THEME }.` );
}
const CONTROL = 'https://example.com/control';

// Opens the fixture post and refuses anything that isn't it: a non-200, a
// redirect (a login page answers 200), another theme, or a theme control
// that did not apply.
async function open( page, params = {} ) {
	const query = new URLSearchParams( params ).toString();
	const response = await page.goto( PATH + ( query ? `?${ query }` : '' ) );
	expect( response, 'fixture post response' ).not.toBeNull();
	expect( response.status(), 'fixture post status' ).toBe( 200 );
	expect( new URL( page.url() ).pathname, 'no redirect' ).toBe( PATH );
	const marker = page.locator( 'script#swi-e2e-applied' );
	await expect( marker, 'E2E theme controls are loaded' ).toHaveCount( 1 );
	const { theme, applied } = JSON.parse( await marker.textContent() );
	expect( theme, 'active theme' ).toBe( THEME );
	const asked = Object.entries( params ).map( ( [ k, v ] ) => `${ k.replace( 'swi_e2e_', '' ) }=${ v }` );
	expect( [ ...applied ].sort(), 'every requested theme control applied' ).toEqual( asked.sort() );
	if ( THEME === 'ipsum' ) {
		await page.waitForFunction( () => {
			const bar = getComputedStyle( document.body, '::before' );
			return bar.animationName === 'ipsum-arrival' && bar.opacity === '0';
		} );
	}
}

const comment = ( page, key ) => page.locator( `li#comment-${ fixture[ key ] }` );

// Text and underline contrast for a link, from computed styles composited over
// the link's whole ancestry: each ancestor's background goes under the text,
// underline and background pixels, then its opacity fades that group. Colors
// go through a canvas, so oklch(), color() and system colors come back as
// sRGB. It refuses the compositing it can detect: a link that fails
// checkVisibility (visibility, opacity), a text fill unlike its color, and,
// on any ancestor, a background image, filter, backdrop filter, blend mode,
// clip-path or clip, or a painting ::before or ::after, and a cover that
// hit-testing finds at the link's center. It doesn't prove the link is free
// of every overlay: a pointer-events:none cover or one that misses the center
// escapes it. Overlays are theme paint; SWI ships none.
function measure( link ) {
	const canvas = document.createElement( 'canvas' );
	canvas.width = canvas.height = 1;
	const ctx = canvas.getContext( '2d', { willReadFrequently: true } );
	const rgba = ( css ) => {
		ctx.clearRect( 0, 0, 1, 1 );
		ctx.fillStyle = '#000';
		ctx.fillStyle = css;
		ctx.fillRect( 0, 0, 1, 1 );
		const d = ctx.getImageData( 0, 0, 1, 1 ).data;
		return [ d[ 0 ], d[ 1 ], d[ 2 ], d[ 3 ] / 255 ];
	};
	const over = ( top, bottom ) => {
		const a = top[ 3 ] + bottom[ 3 ] * ( 1 - top[ 3 ] );
		if ( ! a ) {
			return [ 0, 0, 0, 0 ];
		}
		return [ 0, 1, 2 ].map( ( i ) => ( top[ i ] * top[ 3 ] + bottom[ i ] * bottom[ 3 ] * ( 1 - top[ 3 ] ) ) / a ).concat( a );
	};
	const fade = ( c, o ) => [ c[ 0 ], c[ 1 ], c[ 2 ], c[ 3 ] * o ];
	const lum = ( c ) => {
		const [ r, g, b ] = c.slice( 0, 3 ).map( ( v ) => {
			v /= 255;
			return v <= 0.04045 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4;
		} );
		return 0.2126 * r + 0.7152 * g + 0.0722 * b;
	};
	const ratio = ( a, b ) => {
		const [ hi, lo ] = [ lum( a ), lum( b ) ].sort( ( x, y ) => y - x );
		return ( hi + 0.05 ) / ( lo + 0.05 );
	};
	const name = ( n ) => n.tagName.toLowerCase() + ( n.id ? `#${ n.id }` : '' );

	const box = link.getBoundingClientRect();
	if ( box.width < 1 || box.height < 1 ) {
		return { problem: `${ name( link ) } has no painted box` };
	}
	link.scrollIntoView( { block: 'center' } );
	if ( ! link.checkVisibility( { visibilityProperty: true, opacityProperty: true, contentVisibilityAuto: true } ) ) {
		return { problem: `${ name( link ) } is not visible (visibility, opacity 0, display or content-visibility)` };
	}
	const own = getComputedStyle( link );
	// Forced colors force color but report -webkit-text-fill-color resolved
	// against the author's color, so compare the two with forcing off.
	const forced = matchMedia( '(forced-colors: active)' ).matches;
	const previous = link.style.forcedColorAdjust;
	if ( forced ) {
		link.style.forcedColorAdjust = 'none';
	}
	const authored = getComputedStyle( link );
	const fillDiffers = rgba( authored.webkitTextFillColor || authored.color ).join() !== rgba( authored.color ).join();
	const fillText = `${ authored.webkitTextFillColor } differs from color ${ authored.color }`;
	if ( forced ) {
		link.style.forcedColorAdjust = previous;
	}
	if ( fillDiffers ) {
		return { problem: `${ name( link ) } text fill ${ fillText }` };
	}
	let text = rgba( own.color );
	let underline = rgba( own.textDecorationColor );
	let background = [ 0, 0, 0, 0 ];
	for ( let node = link; node; node = node.parentElement ) {
		const cs = getComputedStyle( node );
		if ( cs.backgroundImage !== 'none' ) {
			return { problem: `background-image on ${ name( node ) }` };
		}
		if ( cs.filter !== 'none' || ( cs.backdropFilter || 'none' ) !== 'none' ) {
			return { problem: `filter on ${ name( node ) }` };
		}
		if ( cs.mixBlendMode !== 'normal' ) {
			return { problem: `blend mode on ${ name( node ) }` };
		}
		if ( cs.clipPath !== 'none' || ( cs.clip && cs.clip !== 'auto' ) ) {
			return { problem: `clip-path or clip on ${ name( node ) }` };
		}
		for ( const pe of [ '::before', '::after' ] ) {
			const ps = getComputedStyle( node, pe );
			if ( ps.content === 'none' || ps.content === 'normal' || ps.opacity === '0' ) {
				continue;
			}
			if ( rgba( ps.backgroundColor )[ 3 ] > 0 || ps.backgroundImage !== 'none' || ps.opacity !== '1' || ps.filter !== 'none' || ( ps.backdropFilter || 'none' ) !== 'none' ) {
				return { problem: `${ pe } paints on ${ name( node ) }` };
			}
		}
		const layer = rgba( cs.backgroundColor );
		text = over( text, layer );
		underline = over( underline, layer );
		background = over( background, layer );
		const o = parseFloat( cs.opacity );
		if ( o < 1 ) {
			text = fade( text, o );
			underline = fade( underline, o );
			background = fade( background, o );
		}
	}
	const rect = link.getClientRects()[ 0 ] || box;
	const hit = document.elementFromPoint( rect.left + rect.width / 2, rect.top + rect.height / 2 );
	if ( ! hit || ! ( hit === link || link.contains( hit ) ) ) {
		return { problem: `${ name( link ) } is covered by ${ hit ? name( hit ) : 'nothing hit-testable' } at its center` };
	}
	if ( background[ 3 ] < 1 && /dark/.test( getComputedStyle( document.documentElement ).colorScheme ) ) {
		return { problem: 'the root is not opaque, and the canvas follows a dark color-scheme' };
	}
	const canvasColor = [ 255, 255, 255, 1 ];
	text = over( text, canvasColor );
	underline = over( underline, canvasColor );
	background = over( background, canvasColor );
	return {
		color: own.color,
		background: `rgb(${ background.slice( 0, 3 ).map( Math.round ).join( ', ' ) })`,
		text: ratio( text, background ),
		underline: own.textDecorationLine.includes( 'underline' ) ? ratio( underline, background ) : null,
	};
}

async function labelAndControl( page, key ) {
	const li = comment( page, key );
	await expect( li, `comment ${ key }` ).toHaveCount( 1 );
	const label = li.locator( '.swi-source-label a' );
	await expect( label, `${ key } source label` ).toHaveCount( 1 );
	await expect( label, `${ key } source label` ).toBeVisible();
	const control = li.locator( `.wp-block-comment-content p:not(.swi-source-label) a[href="${ CONTROL }"]` );
	await expect( control, `${ key } control link` ).toHaveCount( 1 );
	return { label: await label.evaluate( measure ), control: await control.evaluate( measure ) };
}

test( 'imported comments carry only plugin classes and plugin-scoped CSS', async ( { page } ) => {
	await open( page );

	for ( const [ key, { network, source } ] of Object.entries( IMPORTED ) ) {
		const li = comment( page, key );
		await expect( li ).toHaveCount( 1 );
		await expect( li ).toHaveClass( new RegExp( `(^|\\s)swi-provider-${ key }(\\s|$)` ) );
		const label = li.locator( '.swi-source-label' );
		await expect( label ).toHaveCount( 1 );
		await expect( label.locator( 'a' ) ).toHaveAttribute( 'href', source );
		await expect( label.locator( 'a' ) ).toContainText( `Originally posted on ${ network }` );
	}
	const plain = comment( page, 'plain' );
	await expect( plain ).toHaveCount( 1 );
	expect( await plain.getAttribute( 'class' ) ).not.toMatch( /(^|\s)swi-/ );
	await expect( plain.locator( '.swi-source-label' ) ).toHaveCount( 0 );

	const siteClasses = await page.evaluate( () => [ ...document.querySelectorAll( '[class]' ) ]
		.flatMap( ( el ) => [ ...el.classList ] )
		.filter( ( c ) => /^(single-post__|cr-|courtneyr)/.test( c ) ) );
	expect( siteClasses, 'courtneyr.dev classes on the page' ).toEqual( [] );

	const audit = await page.evaluate( () => {
		const sheet = [ ...document.styleSheets ].find( ( s ) => ( s.href || '' ).includes( '/social-webmention-importer/assets/css/front.css' ) );
		if ( ! sheet ) {
			return { problems: [ 'front.css is not on the page' ], rules: 0 };
		}
		const paint = /^(color|background-color|background-image|border-(top|right|bottom|left)-color|outline-color|fill|stroke|box-shadow|text-shadow|text-decoration-color|-webkit-text-fill-color|caret-color|font-family)$/;
		const themePaint = /^(currentcolor|inherit|initial|transparent|none|var\(--wp--preset--[a-z-]+--[a-z0-9-]+(,[^)]*)?\))$/i;
		const problems = [];
		let rules = 0;
		for ( const rule of sheet.cssRules ) {
			if ( ! ( rule instanceof CSSStyleRule ) ) {
				problems.push( `unexpected rule ${ rule.cssText }` );
				continue;
			}
			rules++;
			for ( const selector of rule.selectorText.split( ',' ) ) {
				if ( ! selector.includes( '.swi-' ) ) {
					problems.push( `selector ${ selector.trim() } doesn't target plugin markup` );
				}
			}
			if ( rule.cssText.includes( '--cr-' ) ) {
				problems.push( `${ rule.selectorText } uses a --cr- token` );
			}
			for ( const prop of rule.style ) {
				const value = rule.style.getPropertyValue( prop ).trim();
				if ( paint.test( prop ) && ! themePaint.test( value ) ) {
					problems.push( `${ rule.selectorText } ${ prop }: ${ value }` );
				}
				if ( /^text-decoration-(style|thickness)$/.test( prop ) && value !== 'initial' ) {
					problems.push( `${ rule.selectorText } ${ prop }: ${ value } overrides the theme's underline` );
				}
				if ( prop === 'font-size' && ! /^var\(--wp--preset--font-size--/.test( value ) ) {
					problems.push( `${ rule.selectorText } font-size: ${ value } is not a theme preset` );
				}
			}
		}
		return { problems, rules };
	} );
	expect( audit.rules, 'front.css rules read' ).toBeGreaterThan( 0 );
	expect( audit.problems ).toEqual( [] );
} );

for ( const small of [ null, '1.0625rem', '0.75rem' ] ) {
	test( `source label follows the theme's small preset (${ small || 'theme default' })`, async ( { page } ) => {
		await open( page, small ? { swi_e2e_small: small } : {} );
		for ( const key of Object.keys( IMPORTED ) ) {
			const sizes = await comment( page, key ).locator( '.swi-source-label' ).evaluate( ( label ) => {
				const probe = document.createElement( 'span' );
				probe.style.fontSize = 'var(--wp--preset--font-size--small)';
				label.parentElement.appendChild( probe );
				const preset = getComputedStyle( probe ).fontSize;
				probe.remove();
				return { label: getComputedStyle( label ).fontSize, preset };
			} );
			if ( small ) {
				expect( sizes.preset, 'override reached the preset' ).toBe( `${ parseFloat( small ) * 16 }px` );
			}
			expect( sizes.label, `${ key } label size` ).toBe( sizes.preset );
		}
	} );
}

// A theme without its own `small` still gets core's: WordPress prints core's
// default `small` (13px) variable whether the theme's defaultFontSizes is on
// or off. The 0.875rem fallback applies only where no
// --wp--preset--font-size--small variable exists at all, reproduced here by
// making it invalid on every element. Any theme value is used as given; the
// plugin doesn't clamp it.
for ( const [ small, expected ] of [ [ 'none', '13px' ], [ 'core', '13px' ] ] ) {
	test( `source label when the theme has no small preset (core defaults ${ small === 'core' ? 'on' : 'off' })`, async ( { page } ) => {
		await open( page, { swi_e2e_small: small } );
		const declared = await page.evaluate( () => getComputedStyle( document.documentElement ).getPropertyValue( '--wp--preset--font-size--small' ).trim() );
		expect( declared, 'core still prints the small variable' ).not.toBe( '' );
		for ( const key of Object.keys( IMPORTED ) ) {
			const size = await comment( page, key ).locator( '.swi-source-label' ).evaluate( ( label ) => getComputedStyle( label ).fontSize );
			expect( size, `${ key } label size` ).toBe( expected );
		}
	} );
}

test( 'source label falls back to 0.875rem with no small variable at all', async ( { page } ) => {
	await open( page );
	const sizes = await page.evaluate( ( ids ) => {
		const style = document.createElement( 'style' );
		style.textContent = '*{--wp--preset--font-size--small:initial!important}';
		document.body.append( style );
		return ids.map( ( id ) => getComputedStyle( document.querySelector( `li#comment-${ id } .swi-source-label` ) ).fontSize );
	}, [ fixture.linkedin, fixture.x ] );
	expect( sizes ).toEqual( [ '14px', '14px' ] );
} );

const looks = [
	{ name: 'default', params: {} },
	...VARIATIONS.map( ( v ) => ( { name: v, params: { swi_e2e_variation: v } } ) ),
	{ name: 'OS dark', params: {}, media: { colorScheme: 'dark' } },
	{ name: 'forced colors', params: {}, media: { forcedColors: 'active' } },
];
for ( const look of looks ) {
	test( `source label contrast: ${ look.name }`, async ( { page } ) => {
		if ( look.media ) {
			await page.emulateMedia( look.media );
		}
		await open( page, look.params );
		for ( const key of Object.keys( IMPORTED ) ) {
			const { label, control } = await labelAndControl( page, key );
			expect( label.problem, `${ key } label measurable` ).toBeUndefined();
			expect( label.color, `${ key } label paints like the theme's own comment link` ).toBe( control.color );
			expect( label.text, `${ key } label text on ${ label.background }` ).toBeGreaterThanOrEqual( 4.5 );
			expect( label.underline, `${ key } underline on ${ label.background }` ).toBeGreaterThanOrEqual( 3 );
		}
	} );
}

// A theme's underline (style, color, thickness) must reach the label link as
// it reaches a plain link in the same comment: the plugin sets only the line.
test( 'source label keeps the theme underline style, color and thickness', async ( { page } ) => {
	await open( page, { swi_e2e_underline: '1' } );
	for ( const key of Object.keys( IMPORTED ) ) {
		const li = comment( page, key );
		const read = ( el ) => {
			const cs = getComputedStyle( el );
			return { line: cs.textDecorationLine, style: cs.textDecorationStyle, color: cs.textDecorationColor, thickness: cs.textDecorationThickness };
		};
		const label = await li.locator( '.swi-source-label a' ).evaluate( read );
		const control = await li.locator( `.wp-block-comment-content p:not(.swi-source-label) a[href="${ CONTROL }"]` ).evaluate( read );
		expect( control.style, 'the planted theme underline reached the control link' ).toBe( 'wavy' );
		expect( label.line, `${ key } label underline line` ).toContain( 'underline' );
		expect( { style: label.style, color: label.color, thickness: label.thickness }, `${ key } label underline` ).toEqual( { style: control.style, color: control.color, thickness: control.thickness } );
	}
} );

// Author colors on the Comment Content block. The label must take exactly the
// paint the theme gives a link in that block; contrast is then the author's
// and the theme's choice, so the label is held to whatever the control link gets.
for ( const colors of [ 'text', 'background', 'both', 'link' ] ) {
	test( `source label follows author colors on Comment Content: ${ colors }`, async ( { page } ) => {
		await open( page, { swi_e2e_colors: colors } );
		for ( const key of Object.keys( IMPORTED ) ) {
			const { label, control } = await labelAndControl( page, key );
			expect( label.problem ).toBeUndefined();
			expect( control.problem ).toBeUndefined();
			expect( label.color, `${ key } label color` ).toBe( control.color );
			expect( label.background, `${ key } label background` ).toBe( control.background );
			expect( label.text ).toBeGreaterThanOrEqual( Math.min( 4.5, control.text ) - 0.01 );
		}
	} );
}

// The evaluator itself, on probes injected into the fixture page. A clean
// black link on white measures 21:1. A wrapper at opacity 0.2 above the
// opaque paragraph paints about 1.61:1, so the walk can't stop at the
// paragraph. Anything that hides the text, paints over it, or can't be
// composited must make the measurement fail, not pass.
for ( const probe of [
	{ name: 'clean control', expect: { text: 21 } },
	{ name: 'group opacity above the opaque fill', wrapper: 'opacity:0.2', expect: { text: 1.61 } },
	{ name: 'filter above the opaque fill', wrapper: 'filter:blur(0px) contrast(0.2)', expect: { problem: /filter/ } },
	{ name: 'backdrop filter above the opaque fill', wrapper: 'backdrop-filter:blur(2px)', expect: { problem: /filter/ } },
	{ name: 'blend mode above the opaque fill', wrapper: 'mix-blend-mode:difference', expect: { problem: /blend/ } },
	{ name: 'visibility hidden', link: 'visibility:hidden', expect: { problem: /visible/ } },
	{ name: 'clip-path inset(50%)', link: 'clip-path:inset(50%)', expect: { problem: /clip/ } },
	{ name: 'transparent text fill', link: '-webkit-text-fill-color:transparent', expect: { problem: /fill/ } },
	{ name: 'ancestor at opacity 0', wrapper: 'opacity:0', expect: { problem: /visible/ } },
	{ name: 'white ::after at opacity 0.8 over the text', wrapper: 'position:relative', sheet: '.swi-probe-wrap::after{content:"";position:absolute;inset:0;background:#fff;opacity:.8}', expect: { problem: /::after/ } },
	{ name: 'translucent white ::before over the text', wrapper: 'position:relative', sheet: '.swi-probe-wrap::before{content:"";position:absolute;inset:0;z-index:1;background:rgb(255 255 255/.85)}', expect: { problem: /::before/ } },
	{ name: 'transparent ::before allows hit testing through it', wrapper: 'position:relative', sheet: '.swi-probe-wrap::before{content:"";position:absolute;inset:0;background:#fff;opacity:0;pointer-events:none}', expect: { text: 21 } },
	{ name: 'transparent ::before intercepts hit testing', wrapper: 'position:relative', sheet: '.swi-probe-wrap::before{content:"";position:absolute;inset:0;background:#fff;opacity:0}', expect: { problem: /covered/ } },
	{ name: 'positioned sibling over the text', sibling: 'position:absolute;inset:0;background:rgb(255 255 255/.85)', expect: { problem: /covered/ } },
	// Known limit, not fixed: a cover with pointer-events:none passes the
	// single-point hit test, so the evaluator reads 21:1 where about 1.41:1
	// is painted. Overlays are theme paint; SWI ships none.
	{ name: 'pointer-events:none sibling over the text (known limit)', sibling: 'position:absolute;inset:0;pointer-events:none;background:rgb(255 255 255/.85)', expect: { problem: /covered/ }, limit: 'a pointer-events:none cover escapes the single-point hit test' },
] ) {
	( probe.limit ? test.fixme : test )( `contrast evaluator: ${ probe.name }`, async ( { page } ) => {
		await open( page );
		const result = await page.evaluate( ( [ src, p ] ) => {
			const run = new Function( `return (${ src })` )();
			if ( p.sheet ) {
				const style = document.createElement( 'style' );
				style.textContent = p.sheet;
				document.head.append( style );
			}
			const wrap = document.createElement( 'div' );
			wrap.className = 'swi-probe-wrap';
			wrap.style.cssText = p.wrapper || '';
			const para = document.createElement( 'p' );
			para.style.cssText = 'background:#fff;color:#000;margin:0';
			const a = document.createElement( 'a' );
			a.href = '#probe';
			a.textContent = 'probe link';
			a.style.cssText = `color:#000;text-decoration:underline;${ p.link || '' }`;
			para.append( a );
			wrap.append( para );
			const host = document.createElement( 'div' );
			host.style.cssText = 'background:#fff;position:relative';
			host.append( wrap );
			if ( p.sibling ) {
				const cover = document.createElement( 'div' );
				cover.style.cssText = p.sibling;
				host.append( cover );
			}
			document.body.prepend( host );
			return run( a );
		}, [ measure.toString(), probe ] );
		if ( probe.expect.problem ) {
			expect( result.problem, 'measurement refused' ).toMatch( probe.expect.problem );
		} else {
			expect( result.problem, 'measurable' ).toBeUndefined();
			expect( Math.abs( result.text - probe.expect.text ), `text ratio ${ result.text }` ).toBeLessThan( 0.05 );
		}
	} );
}
