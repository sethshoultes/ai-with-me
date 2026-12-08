// admin.js's Your AI apps row (#342, #346) driven in jsdom against tests/js/fixtures/apps-row.html, which PublishTest pins
// to the row's own PHP markup: an administrator on an editor's connection holding Public and Private.
// Run: node --test tests/js/admin.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const root = new URL( '../../', import.meta.url );
const js = readFileSync( new URL( 'assets/admin.js', root ), 'utf8' );
const row = readFileSync( new URL( 'tests/js/fixtures/apps-row.html', root ), 'utf8' );

function page() {
	const dom = new JSDOM( `<!doctype html><html lang="en-US"><body><div class="wrap aiwm">${ row }</div></body></html>`, {
		url: 'http://localhost/wp-admin/admin.php?page=ai-with-me',
		runScripts: 'outside-only',
	} );
	const w = dom.window;
	const sent = [];
	w.fetch = ( url, opts ) => {
		sent.push( [ ...opts.body.entries() ] );
		return Promise.resolve( { ok: true, url: 'http://localhost/wp-admin/admin.php?page=ai-with-me&aiwm_done=levels' } );
	};
	let submitted = 0;
	w.HTMLFormElement.prototype.submit = () => {
		submitted++;
	};
	w.eval( js );
	const levels = w.document.querySelector( 'form.aiwm-levels' );
	const role = w.document.querySelector( 'form.aiwm-role' );
	const change = ( el ) => el.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
	const box = ( v ) => levels.querySelector( `input[value=${ v }]` );
	return { w, sent, submitted: () => submitted, levels, role, change, box, pending: levels.querySelector( '.aiwm-pending' ), save: levels.querySelector( 'button[type=submit]' ) };
}
const settle = () => new Promise( ( r ) => setTimeout( r, 0 ) );

test( 'the fixture is the row it claims to be', () => {
	const p = page();
	assert.ok( p.box( 'public' ).checked && p.box( 'private' ).checked );
	assert.match( p.levels.getAttribute( 'data-aiwm-only' ), /^Once you save, only Edi Tor can turn \{levels\} back on\.$/ );
} );

test( 'a tick or a pick alone never saves, and Save stays off until something differs', async () => {
	const p = page();
	assert.equal( p.save.disabled, true, 'nothing to save at rest' );
	p.box( 'private' ).checked = false;
	p.change( p.box( 'private' ) );
	assert.equal( p.save.disabled, false );
	const select = p.role.querySelector( 'select' );
	select.value = 'drafts';
	p.change( select );
	await settle();
	assert.equal( p.sent.length, 0, 'no request' );
	assert.equal( p.submitted(), 0, 'no form submit' );
	p.box( 'private' ).checked = true;
	p.change( p.box( 'private' ) );
	assert.equal( p.save.disabled, true, 'back to what is saved: nothing to save' );
} );

test( 'an untick shows who can turn it back on, naming the levels, and a re-tick clears it', () => {
	const p = page();
	p.box( 'private' ).checked = false;
	p.change( p.box( 'private' ) );
	assert.equal( p.pending.hidden, false );
	assert.equal( p.pending.textContent, 'Once you save, only Edi Tor can turn Private back on.' );
	p.box( 'public' ).checked = false;
	p.change( p.box( 'public' ) );
	assert.equal( p.pending.textContent, 'Once you save, only Edi Tor can turn Public and Private back on.' );
	p.box( 'public' ).checked = true;
	p.box( 'private' ).checked = true;
	p.change( p.box( 'private' ) );
	assert.equal( p.pending.hidden, true );
} );

test( 'Save sends the form once, and a level saved off greys out, as it would after a reload', async () => {
	const p = page();
	p.box( 'private' ).checked = false;
	p.change( p.box( 'private' ) );
	p.save.click();
	await settle();
	await settle();
	assert.equal( p.sent.length, 1 );
	assert.deepEqual( p.sent[ 0 ].filter( ( [ k ] ) => 'levels[]' === k ), [ [ 'levels[]', 'public' ] ] );
	assert.equal( p.box( 'private' ).disabled, true, 'only its own person can tick it back' );
	assert.equal( p.box( 'public' ).disabled, false );
	assert.equal( p.save.disabled, true );
	assert.equal( p.pending.hidden, true );
	assert.equal( p.levels.querySelector( '.aiwm-saved' ).hidden, false );
} );

test( 'Save with no level ticked sends nothing and says why', async () => {
	const p = page();
	p.box( 'private' ).checked = false;
	p.box( 'public' ).checked = false;
	p.change( p.box( 'public' ) );
	p.save.click();
	await settle();
	assert.equal( p.sent.length, 0 );
	assert.equal( p.levels.querySelector( '.aiwm-refused' ).hidden, false );
} );
