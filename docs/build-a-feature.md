# Build a feature

A feature is a small set of tools that an AI app can use on a WordPress site through AI With Me. You write a plugin that registers one. AI With Me handles the sign-in, the consent page and the checks, so your plugin only has to do its own job.

This page describes contract version 2. The contract changes only by adding. Everything here is read from the plugin's own code (`src/Features.php`, `src/Store/`, `src/ToolsFile.php`, `src/OAuth/Consent.php` and `tools/ai-with-me.tools.json`), so when the two disagree, the code is right and this page is wrong. Please tell us.

## A minimal add-on, start to finish

Say you want an AI app to read a list of notes that your plugin keeps. That is one feature (`notes`) with one tool that only reads (`acme/list-notes`). It takes three files in one folder.

**`acme-notes/acme-notes.php`**

```php
<?php
/**
 * Plugin Name: Acme Notes
 * Description: Lets an AI app read the notes this site keeps.
 * Requires Plugins: ai-with-me
 */

defined( 'ABSPATH' ) || exit;

add_action( 'aiwm_register_features', function () {
	\AIWithMe\Features::register( array(
		'id'         => 'notes',
		'contract'   => 1,
		'label'      => 'Notes',
		'consent'    => 'Read the notes this site keeps.',
		'tools_file' => __DIR__ . '/notes.tools.json',
		'tools'      => array(
			'acme/list-notes' => array(
				'execute_callback'    => 'acme_list_notes',
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			),
		),
	) );
} );

/** The tool's handler: returns what the tools file's output_schema promises. */
function acme_list_notes( ?array $input = null ): array {
	$notes = get_option( 'acme_notes', array() );
	return array( 'notes' => array_values( array_map( 'strval', (array) $notes ) ) );
}
```

**`acme-notes/notes.tools.json`**

```json
{
	"version": 1,
	"features": [ "notes" ],
	"tools": [
		{
			"name": "acme/list-notes",
			"feature": "notes",
			"label": "List notes",
			"description": "Returns every note the site keeps, newest last.",
			"input_schema": {
				"type": "object",
				"additionalProperties": false,
				"properties": {}
			},
			"output_schema": {
				"type": "object",
				"additionalProperties": false,
				"properties": {
					"notes": { "type": "array", "items": { "type": "string" } }
				}
			},
			"annotations": { "readonly": true, "destructive": false, "idempotent": true }
		}
	]
}
```

Call `register()` from your own plugin's files, in your plugin's own folder. AI With Me names your plugin from the file that made the call, so a call from a theme, from a must-use plugin in a subfolder, or from a helper in a folder that holds more than one active plugin is refused.

That is the whole add-on. Install it beside AI With Me and the MCP Adapter, activate it, and AI With Me picks the feature up. It starts switched off, as every add-on does (see below).

## The registration fields

Register on the `aiwm_register_features` action. It runs once, before the Abilities API sets up its categories, so register inside the action and not earlier.

| Field | What it is |
|---|---|
| `id` | Lowercase letters, digits and single hyphens, at most 32 characters. |
| `contract` | The contract version you wrote for. A whole number, 2 today. |
| `label` | A short name the sign-in page shows. |
| `consent` | One plain sentence the sign-in page shows, such as "Read the notes this site keeps." |
| `tools_file` | The full path to your tools file. |
| `tools` | One entry per tool, keyed by tool name, each with an `execute_callback` and a `permission_callback`. Both must be callable. |
| `default_on` | Optional. Only features that ship with AI With Me can start on. Yours starts off whatever you pass. |
| `store` | Optional, contract 2 or later. The fields your records carry, name => type. See "Keeping data" below. |
| `stores` | Optional, contract 3 or later, beside a `store`. More stores under the same feature, by name. See "Named stores" below. |

`register()` returns `true` when AI With Me accepted the feature and `false` when it refused it. A refusal also puts a notice on the site's admin screens that names your plugin and says why.

AI With Me finds your plugin from the file that called `register()`. You never pass your own name, so a feature cannot pose as another plugin's.

## The contract version

`contract` says which version of this page you built against. AI With Me today knows version 3. If you pass a version that is newer than the installed AI With Me knows, it refuses your feature and the notice asks the site owner to update AI With Me. If you leave the version out, or pass anything that is not a whole number of 1 or more, it refuses that too.

The contract changes only by adding, so a feature written for version 1 keeps working. Version 2 added `store`, and version 3 added `stores`.

## Keeping data

A feature written for contract 2 can keep records through AI With Me instead of its own tables. This needs AI With Me 0.2.0 or newer. Declare the fields when you register, then ask for your store in your handlers:

```php
'store' => array( 'topics' => 'list', 'shared' => 'bool' ),
// later, in a handler:
$store = \AIWithMe\Store\Stores::for( 'notes' );
```

- **Fields.** At most 8, each `string`, `int`, `bool` or `list` (of strings). A string, or a list item, is at most 191 characters; long text belongs in the body. The names `owner`, `text`, `not`, `or`, `id`, `body`, `created` and `updated` are taken.
- **A record** (`\AIWithMe\Store\Record`) has a UUID `id`, an `owner` (a user id; the only place the owner is kept), your declared `fields`, a `body` kept byte for byte, and UTC `created` and `updated` times.
- **Methods:** `put` (writes the record with that id whole, owner included, so check the owner first), `get`, `query( $where, $limit )` (newest first; an empty filter matches every owner), `delete`, `count`, `export`, `import` and `read_only`. Every one returns a `WP_Error` when the store cannot answer, never an empty result, so check for it.
- **Filters** match `owner`, your fields (a list field matches a string it contains, or `['any' => [...]]`), `text` (every word appears in the body), `not` (`[key => value]`) and one level of `or`. Field values match exactly, case and accents included; `text` ignores case but not accents.
- **Which store** is the site's choice. It is the site's own tables unless an administrator picks another, and your code is the same either way.
- **Adding a store.** A plugin can offer another store: on `aiwm_register_store_providers`, call `\AIWithMe\Store\Stores::add_provider( '<your-slug>/<name>', YourProvider::class )`, a class implementing `\AIWithMe\Store\Provider`. A site whose chosen store is later removed gets errors, never another store's data.
- **Your records are yours.** They are kept under your plugin's basename and your feature id, so another plugin that later uses the same id sees none of them.
- **A deleted user's records are deleted** with the user, whoever their posts go to. In your `uninstall.php`, call `\AIWithMe\Store\Stores::purge( \AIWithMe\Store\Stores::scope( <your main plugin file>, 'notes' ) )`.

### Named stores

A feature written for contract 3 can keep up to 4 more stores beside its own, each with its own fields. They sit under the same feature: the same switch, the same one line on the sign-in page, and no line of their own.

```php
'stores' => array(
	'log' => array( 'fields' => array( 'action' => 'string' ), 'site' => true ),
),
// later:
$log = \AIWithMe\Store\Stores::for( 'notes', 'log' );
```

- **Names** are lowercase letters, digits and hyphens, starting with a letter, at most 32 characters.
- **`site => true`** declares records the site owns, not a person. Only there may a record's `owner` be 0, meaning the site; your feature's own store, and a named store without it, refuse owner 0. Such a store always uses the site's own tables, whichever store the administrator chose, and a user's deletion never touches owner 0's records. A deleted user's records in it are still deleted, so keep a person's id in a field instead of the owner when the record must outlive them, and clear that field yourself on a privacy erase.
- **Uninstall** each one too: `Stores::scope( <your main plugin file>, 'notes', 'log' )`.

## The tools file

One file per plugin. It is format 1.

- `features` lists every feature the file defines, and each tool names one of them in `feature`.
- Every tool needs all seven keys: `name`, `feature`, `label`, `description`, `input_schema`, `output_schema` and `annotations`.
- A tool name is `namespace/tool`, in lowercase letters, digits and hyphens. Use your own namespace.
- Both schemas are objects with `additionalProperties` set to `false`.
- `annotations` needs three true-or-false flags: `readonly`, `destructive` and `idempotent`.
- AI With Me registers the abilities from this file, so a tool's definition cannot drift from it. The tools you pass to `register()` must be the tools the file lists for that feature.
- The file fails as a whole. One bad tool and the feature is refused.

The tools file that ships with AI With Me, `tools/ai-with-me.tools.json`, is a longer example of the same format.

## Destructive tools

A tool may be destructive: it may delete or overwrite something. Say so in its file with `"destructive": true`. That is the only place it is said.

- AI With Me writes the sign-in wording for a destructive tool from that mark, in one line above the Allow button: "These can change or remove what is already on your site: <tool labels>." It never uses your own sentence for it, so a tool cannot hide what it does.
- When a tool becomes destructive in a later release, people who connected before are asked again.
- A tool that only reads is `"readonly": true`. Mark it truthfully, because the sign-in page shows people what they are approving.

## What AI With Me does with your feature

- **Abilities.** Each tool becomes an ability under the category `ai-with-me-<feature id>`. An ability registered any other way is never offered to an AI app.
- **Switched off first.** A feature from another plugin starts off. A site administrator switches it on under AI With Me, in the Features section, which lists each feature with its label, its sentence and the plugin that supplies it. Off means it is not offered, at once. Switching it back on restores it for connections that had already approved it.
- **Consent.** The sign-in page lists each switched-on feature by its label and sentence, and names your plugin beside an add-on's sentence. A person approves the tools when they connect.
- **Connecting again.** A new feature or tool is not offered to a connection that was made before it existed. People connect again. The same happens when a tool moves to another feature, when a plugin changes who provides a feature, and when a tool becomes destructive.
- **Who is acting.** A tool runs as the person who connected, so your permission check sees that person. Write it for the capability the job needs, such as `edit_posts` to read or write posts.
- **The app's role ceiling.** The person chooses what each app may do (Drafts only, Author, Editor or Administrator), and AI With Me narrows `user_has_cap` to that for the app's requests. So check capabilities with `current_user_can()`, never by reading `$user->roles` or `allcaps`, and never add a `user_has_cap` filter at `PHP_INT_MAX`.

## Names AI With Me keeps

AI With Me refuses a feature, and shows a notice naming your plugin, when:

- its id is `read`, `drafts`, `images` or `terms`, which are reserved for the features that ship with AI With Me;
- a tool name starts with `ai-with-me/`, which is reserved too;
- another plugin already registered the same feature id or tool name (the first one wins, and the notice names both plugins);
- it was written for a newer contract than the installed AI With Me knows;
- it registers after the action has run;
- the tools file is missing or invalid, or the handlers do not match the file;
- a required field is missing, or a handler is not callable.

## Updates from ai-with-me.com

An add-on we publish updates through core's signed checker. Its folder and main file must be `<slug>/<slug>.php`, its manifest lives under `https://ai-with-me.com/updates/`, and it is signed with core's keys; an add-on cannot bring its own key or host. Register on `plugins_loaded`, because an add-on's folder can load before `ai-with-me/`, and the wordpress.org build of core has no checker:

```php
add_action( 'plugins_loaded', function () {
	if ( class_exists( '\AIWithMe\Updates\Checker' ) ) {
		\AIWithMe\Updates\Checker::register_for( __FILE__, 'acme-notes', 'https://ai-with-me.com/updates/acme-notes.json' );
	}
} );
```

## Test it with wp-env

AI With Me's own tests run in [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/), which needs Docker. You can run your add-on in the same setup. Put a `.wp-env.json` in your add-on's folder that loads the MCP Adapter, a checkout of AI With Me beside it, and your add-on. The checkout's folder must be named `ai-with-me`, the same name as in your plugin's `Requires Plugins: ai-with-me` line. Download AI With Me from ai-with-me.com/download and unzip it, so its folder is named `ai-with-me`, beside your add-on's folder. Then the `.wp-env.json`:

```json
{
	"plugins": [
		"https://downloads.wordpress.org/plugin/mcp-adapter.0.7.2.zip",
		"../ai-with-me",
		"."
	],
	"phpVersion": "8.2"
}
```

Then start it and ask WordPress whether your tool exists:

```
npx wp-env start
npx wp-env run cli wp eval 'var_dump( wp_has_ability( "acme/list-notes" ) );'
```

`bool(true)` means AI With Me accepted your feature and registered the tool. If you see `bool(false)`, look for a notice on the dashboard at the address `wp-env` prints. A refusal names your plugin and says why.

To switch the feature on, open AI With Me and tick it under Features. To do it from the command line in a test, you can write the switch yourself. This uses the option `aiwm_features` and `Features::switch_key()`, which are not part of the public contract and may change:

```
npx wp-env run cli wp eval 'wp_get_abilities(); update_option( "aiwm_features", array( AIWithMe\Features::switch_key( "notes" ) => true ) );'
```

For tests that run in PHPUnit, the plugin's own `tests/Integration/FeaturesTest.php` and `tests/fixtures/plugins/example-addon.php` show how it checks refusals, names and the switch. Start from them.

## Changing your tools later

Change a tool only by adding. A new release may add a tool, an optional input or an output field. It may not rename or remove a tool, remove or rename a field, make an optional input required, or narrow a type. A breaking change is a new tool name, such as `acme/list-notes-2`, and the old tool stays for a while.

## What is not public

Anything not on this page may change without notice. That includes the filters and hooks that exist only for AI With Me's own add-ons.
