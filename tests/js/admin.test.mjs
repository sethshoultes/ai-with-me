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

test( 'picking an app opens the folded steps under the pills (#362)', () => {
	const dom = new JSDOM( '<!doctype html><html><body><section data-aiwm-picker><div class="aiwm-pills" role="tablist">'
		+ '<a role="tab" class="aiwm-pill" href="#claude" aria-selected="true" data-aiwm-pick="claude" data-aiwm-label="Claude">Claude</a>'
		+ '<a role="tab" class="aiwm-pill" href="#grok" aria-selected="false" data-aiwm-pick="grok" data-aiwm-label="Grok">Grok</a></div>'
		+ '<details class="aiwm-appsteps"><summary>Step by step for each app</summary>'
		+ '<ol class="aiwm-steps" data-app="claude"></ol><ol class="aiwm-steps" data-app="grok" hidden></ol></details>'
		+ '</section></body></html>', { url: 'http://localhost/wp-admin/admin.php?page=ai-with-me', runScripts: 'outside-only' } );
	const w = dom.window;
	w.eval( js );
	const fold = w.document.querySelector( 'details.aiwm-appsteps' );
	assert.equal( fold.open, false );
	w.document.querySelector( '[data-aiwm-pick=grok]' ).dispatchEvent( new w.MouseEvent( 'click', { bubbles: true, cancelable: true } ) );
	assert.equal( fold.open, true, 'the fold opens' );
	assert.equal( w.document.querySelector( 'ol[data-app=grok]' ).hidden, false, 'with the picked app\'s steps' );
	assert.equal( w.document.querySelector( 'ol[data-app=claude]' ).hidden, true );
} );


test( 'opening an ask or a disconnect puts focus on its button, so the next key acts on it (#378)', async () => {
	const ask = ( cls ) => `<details class="${ cls }"><summary>Open</summary><span class="aiwm-ask-text">Why.</span> `
		+ '<form method="post" action="/wp-admin/admin-post.php" style="display:inline"><button type="submit">Yes</button></form> '
		+ '<a class="aiwm-cancel" href="#">Cancel</a></details>';
	const dom = new JSDOM( `<!doctype html><html><body>${ ask( 'aiwm-ask' ) }${ ask( 'aiwm-confirm' ) }<details class="aiwm-learn"><summary>Learn more</summary><p><button>x</button></p></details></body></html>`,
		{ url: 'http://localhost/wp-admin/admin.php?page=ai-with-me', runScripts: 'outside-only' } );
	const w = dom.window;
	w.eval( js );
	for ( const cls of [ 'aiwm-ask', 'aiwm-confirm' ] ) {
		const d = w.document.querySelector( `details.${ cls }` );
		d.querySelector( 'summary' ).focus();
		d.open = true;
		await new Promise( ( r ) => setTimeout( r, 10 ) );
		assert.equal( w.document.activeElement, d.querySelector( 'button[type=submit]' ), cls );
	}
	const edit = w.document.createElement( 'div' );
	edit.innerHTML = '<details class="aiwm-ask"><summary class="button">Edit</summary><form method="post" action="/wp-admin/admin-post.php">'
		+ '<input type="hidden" name="action" value="aiwm_note"><textarea name="text">A note</textarea><button type="submit">Save</button></form></details>';
	w.document.body.append( edit );
	const editAsk = edit.querySelector( 'details' );
	editAsk.querySelector( 'summary' ).focus();
	editAsk.open = true;
	await new Promise( ( r ) => setTimeout( r, 10 ) );
	assert.equal( w.document.activeElement, editAsk.querySelector( 'textarea' ), "a note's Edit puts focus on its text, not on Save" );
	const learn = w.document.querySelector( 'details.aiwm-learn' );
	learn.querySelector( 'summary' ).focus();
	learn.open = true;
	await new Promise( ( r ) => setTimeout( r, 10 ) );
	assert.equal( w.document.activeElement, learn.querySelector( 'summary' ), 'Learn more keeps focus on itself' );
} );
