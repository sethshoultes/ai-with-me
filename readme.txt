=== AI With Me ===
Contributors: sethshoultes
Tags: ai, blogging, drafts, mcp, assistant
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.4.21
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Tell your AI app your idea for a post. It leaves a draft on your site, and you review it and publish it yourself.

== Description ==

You have an idea for a post. Maybe you're on your phone, maybe you're walking the dog. You tell your AI app, and a few seconds later there's a draft waiting on your site.

AI With Me connects the AI app you already use to your WordPress site. You sign in with your normal WordPress login and press Allow once. After that, you can say things like "turn this idea into a post" or "blog what I did today", and the app writes a draft, adds a picture and tags it.

Then you open the link it gives you, read the draft, change what you like, and publish it in WordPress when you're happy.

**What your AI app can do**

* Read your site's name, address, categories and tags.
* Read your recent posts, and read one post in full.
* Write a new post as a draft.
* Change a draft or a pending post that you could edit yourself.
* Add an image to your Media Library, from a web address or sent straight from the app.
* Set the categories and tags on a draft. It can create a new one only when you are allowed to manage categories.

**Drafts by default, publishing when you turn it on**

Your AI app writes drafts. It can publish, schedule or unpublish your own posts only when you allow it: you choose what each app may do when you connect it, and can change that in AI With Me, where every publish is listed with an undo. An administrator can switch publishing off for the whole site. It never deletes anything, and it cannot change a post that is already live. Pages, comments, users, plugins and settings are out of reach.

**Who it works for**

Anyone who can edit posts on the site can connect their own AI app. The app acts as that person, never as someone else, and can only do what that person is allowed to do. Administrators can see and disconnect every connection. Everyone else sees only their own.

**Made for**

AI apps that let you add your own connector. Your site needs a public https address, because these apps reach your site from the internet.

== Installation ==

1. Install and activate the MCP Adapter plugin, which AI With Me needs. Then install and activate AI With Me. WordPress won't activate AI With Me until the adapter is active. AI With Me runs its own MCP server on the adapter, so it turns off the adapter's default server, which it doesn't use.
2. Go to **AI With Me** and copy the address with the Copy button.
3. In your AI app, add a custom connector and paste that address.
4. The app sends you to your own site. Sign in if you aren't already, check the app's name and where it sends you back, and press **Allow**. Only allow it if you just started connecting an AI app yourself.
5. Ask your app for a draft. It gives you a link. Open it, review, and publish in WordPress.

== Frequently Asked Questions ==

= Will it ever publish something without me? =

Not unless you allow it. With Drafts only, everything it writes is a draft that only you and your team can see until a person publishes it. If you let an app act as an Author or above, when you connect it or later in AI With Me, that app can publish and schedule your own posts, and each one is listed there with an undo. The undo cannot recall what publishing already sent out, such as feeds and emails.

= Can another plugin add more? =

Yes, but only if you let it. A plugin that adds tools starts switched off, and an administrator turns it on under **AI With Me**. The sign-in page names the plugin that supplies each extra tool, and says in plain words what it can do, including when a tool can delete. If a plugin later swaps its provider, or a tool becomes able to delete, an app you already connected stops getting that tool. Nothing asks you about it. To use the tool again, connect the app again and read the sign-in page.

= What happens if I don't use an AI app for a while? =

Its connection stops working 30 days after the app last used it. From 7 days before, Your AI apps says the day it stops, and the person it acts as gets an email at 7 days and 1 day before, and once it has stopped, with a link to reconnect. An administrator can turn the emails off in Settings.

= Can it change a post that is already live? =

No. It can only change drafts and pending posts. Ask it to change a live post and it tells you to edit that one in WordPress.

= Is an image it adds private until I publish? =

No. An image goes into your Media Library and has a public address straight away, even before any post that uses it goes live. Anyone who knows that address can open it. Don't ask it to add an image you aren't ready to share. To take one back, delete it from the Media Library.

= How do I disconnect an app? =

Go to **AI With Me** and press **Disconnect** next to it. Its access stops at once. If an app was connected more than once, disconnect each entry.

= What if I delete a user or take away their editing rights? =

Their connections stop working straight away.

= Does it work on a multisite network? =

Not in this version. AI With Me will not activate on a multisite install and tells you so.

= Does it work on a site that is only on my own computer? =

No. Your AI app reaches your site from the internet, so the site needs a public https address.

= The connection fails and my host strips a header. What now? =

Go to **Tools > Site Health**. AI With Me adds two checks there. They tell you if your host drops the sign-in header, and if the sign-in documents can't be found, and what to change.

= What does it store, and what happens when I delete it? =

It keeps a list of the apps you connected, the sign-ins you allowed, and short-lived sign-in records, and, by default, the records of add-ons that store something, such as Memory's notes, all in tables of its own on your site. Deleting the plugin removes those tables and its settings. Your posts and images stay. If you choose a storage add-on for a feature, that add-on keeps its records where it says, and deleting AI With Me does not remove them.

== Screenshots ==

1. Connect an AI app: pick your app, copy your site's address and paste it into the app.
2. The Allow screen, on your own site: check the app's name and what it may do before you allow it.
3. Your AI apps: what each connected app may do on your site, and Disconnect.
4. What your AI apps changed: each draft an app made, which app made it, and Undo.

== External services ==

AI With Me works with outside services only in the cases below, and only after someone signed in to your site acts. The plugin itself never sends your posts, your visitors' details or anything from your database to anyone, except a new draft's title and opening words to the AI provider you connected yourself (below). Each request it makes names the plugin and its version, and never your site's address.

**The AI app you connect.** When you press Allow on your site, your browser goes back to the app with a one-time code, and the app trades it with your site for a key. From then on the app reads and writes on your site, through your site's own address, within what you allowed: the posts, pages and drafts you let it see and change, and, if you add the Memory add-on, the notes you let it see. What the app does with them is up to its maker. The apps the plugin knows by name, and where your browser goes back to:

* ChatGPT, by OpenAI (chatgpt.com). [Terms of use](https://openai.com/policies/terms-of-use/), [privacy policy](https://openai.com/policies/privacy-policy/).
* Claude, by Anthropic (claude.ai, claude.com). [Terms](https://www.anthropic.com/legal/consumer-terms), [privacy policy](https://www.anthropic.com/legal/privacy).
* Muse, by Meta (agent.meta.ai). [Meta AI terms](https://www.facebook.com/legal/ai-terms), [privacy policy](https://www.facebook.com/privacy/policy/).
* The AI With Me phone app, by us (mcp.ai-with-me.com). [Terms of use](https://ai-with-me.com/terms/), [privacy policy](https://ai-with-me.com/privacy/).

Any other app you connect, such as Claude Code or Codex on your own computer, comes back to your own computer, or to the address the app gave when it connected.

**An app's connection details.** When an app identifies itself with a web address instead of registering, the plugin fetches that one address, after you have signed in on your site, to read the app's name and where it may send you back. The AI With Me phone app is one of these: its details are at https://mcp.ai-with-me.com/app/client.json. Like any web request, this shows your server's IP address. Nothing else about your site is sent. The answer is limited to 5 KB. The plugin makes at most 10 of these requests per signed-in person every 10 minutes, and 100 an hour for the whole site, and keeps a good answer for an hour.

**An image's address.** When your AI app asks it to add an image from a web address, the plugin downloads that one address from your server. It accepts only JPEG, PNG, GIF and WebP images, up to 10 MB, and gives up after 10 seconds. Like any web request, this shows your server's IP address. Nothing else about your site is sent.

The addresses in these two cases are chosen by your AI app and not by us. The plugin needs no account.

**Your own AI provider, for a draft's featured image.** When your AI app makes a draft, and you have connected an AI provider such as Google or OpenAI with your own key in Settings → Connectors, WordPress's own AI client sends that provider the draft's title and its excerpt (or its first 40 words), to make one featured image and one sentence of alt text. If the provider answers with the image's web address, the plugin downloads it as above. The plugin uses only that key, through WordPress, and never reads it. The provider's terms and privacy policy are the ones you agreed to when you got the key. With no provider connected, nothing is sent, and the draft has no featured image. An app can also ask for none.

**Update checks.** About twice a day, the plugin asks ai-with-me.com for its newest version, and it downloads the new version from there when you update. An add-on we publish asks for its own updates the same way. Like any web request, this shows your server's IP address. Nothing else is sent.

== For developers ==

= Add a feature =

A plugin adds tools to AI With Me as a feature. It registers the feature on the `aiwm_register_features` action, which runs once, before the Abilities API sets up its categories. A feature has an id, the contract version it was written for, a label, one sentence that the sign-in page shows, the path to its tools file, and a handler and a permission check for each tool.

The full guide, with a complete example plugin, is [Build a feature](https://github.com/sethshoultes/ai-with-me/blob/main/docs/build-a-feature.md).

* AI With Me reads the tools file and registers the abilities itself, under the category `ai-with-me-<feature id>`, so a tool's definition cannot drift from its file. An ability registered any other way is never offered to an AI app.
* A feature from another plugin starts switched off. Only features that ship with AI With Me start on.
* A tool may be destructive if its tools file says so. AI With Me writes the sign-in wording for it from that mark, never from the add-on's own sentence.
* The sign-in page names the plugin that supplies each add-on feature. A new feature or tool needs people to connect again, and so does a change of provider or a tool becoming destructive.
* Tool names use your own namespace, such as `acme/notes`. The `ai-with-me/` prefix and the ids `read`, `drafts`, `images` and `terms` are reserved. If two plugins claim the same id or tool name, the first one wins and the site shows a notice naming both.
* Registering after the action has run is refused, and so is a feature written for a newer contract than the installed AI With Me knows.

= Behind a proxy or CDN =

Sign-in limits count requests per visitor address. Behind a reverse proxy or CDN, WordPress sees the proxy's address for everyone, so one caller can use up a limit for all visitors. Add a small filter that returns the real visitor address from the header your proxy sets. Use that header only when the request really came from your own proxy, because anyone can send a header of their own:

`add_filter( 'aiwm_client_ip', function ( $ip ) { $proxies = array( '203.0.113.10' ); return in_array( $ip, $proxies, true ) && isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? $_SERVER['HTTP_CF_CONNECTING_IP'] : $ip; } );`

Replace the example address with the addresses your proxy connects from. Tools > Site Health > Info > AI With Me shows which address is in use.

== Changelog ==

= 0.4.21 =
* Undo keeps an image that a case study shows as its video's cover.
* Text an AI app reads from a post and sends back no longer shows character codes.
* A link to one of your site's own pages keeps its address when it has a colon in it.

= 0.4.20 =
* The plugin names its author, Seth Shoultes, so WordPress's Plugins screen shows who made it.
* Connect steps: Claude Code adds the server as ai-with-me, the same name it has everywhere else.
* Connect steps: if ChatGPT says "Unknown tool" when it saves or looks up a note, its note says to remove AI With Me from its apps and add it again.
* Memory: "Saved by" names a forwarded email or a form entry as such, and an imported note as imported, instead of "no longer connected". Editing such a note here keeps where it came from.

= 0.4.19 =
* Your AI apps: a connection says the day it stops working when its app hasn't been used for a while, and that it stopped, with Reconnect. The person it acts as gets an email 7 days and 1 day before, and once it has stopped. Turn the emails off in Settings.
* Your AI apps: the help on May do says what it does: pick, then press Save.

= 0.4.18 =
* Your AI apps, Memory and Settings: each section that opens in place is named for what it holds, such as "What this address is" or "Where your notes are kept", instead of "Learn more".

= 0.4.17 =
* Your AI apps: the box opens with one prompt to copy into your AI app, naming your site's address, with one Copy button. The app pills stay in view, a connected app has a green dot, and each app's steps, the address and the phone QR code sit folded under "Step by step for each app".
* Your AI apps: asks such as Disconnect open as buttons with Cancel, and the button you need gets the focus.
* The Allow screen says what the app can do on its own, and how to take that back later.
* Drafts: if you connected your own AI provider in Settings → Connectors, a draft an AI app makes gets a featured image and one sentence of alt text. With no provider connected, nothing is sent.
* More: Undo checks whether an image is in use when you press it, and a change saved in the same second as its record shows as changed.

= 0.4.16 =
* More: every draft, edit, image and term change an AI app makes is recorded and listed, and you can undo each one while nobody has changed it since. A draft goes to the trash, an edit goes back to the revision before it, an unused image is deleted after you confirm, and terms come back. One that has changed since says "Changed since", and an image in use says "In use".
* Your notes: Edit and Forget on your own notes. An edited note names you, not the app that wrote the old text.
* Publishing: AI apps always see the publish tools. When the switch is off, or the person can't publish, the app is told so in plain words.
* On CloudPanel, the sign-in fix is one line in your site's Vhost tab, and AI With Me says so in plain words.
* Connecting Gemini: the steps say it needs a personal Google account in the US. Work and school accounts can't add it.

= 0.4.15 =
* Your AI apps: May do and Can see save only when you press Save, never on a pick or a tick. Save stays grey until something changed. On someone else's connection, unticking a level first says that only that person can turn it back on.
* Your AI apps: that warning shows with JavaScript off too, and a level saved off on someone else's connection greys out at once, as it does after a reload.
* Your AI apps: "(connected)" keeps its space, the tabs fit on a phone, and a row in Your notes opens wherever you click it.
* More: the two undo lists are tables. A published post that has changed since says "Changed since" instead of offering an Undo that can only fail.
* An app connected with Tasks and no Memory is never offered Team, and its Allow screen and row talk about tasks, not notes.

= 0.4.14 =
* Your AI apps is one box, the same as on ai-with-me.com: each app with what it may do, its Can see levels and where publishing stands. A button there brings you back to the app it changed.
* The Memory tab shows your notes as a table, with the count in its heading; a row opens the whole note.
* Add-ons can keep up to 16 fields on a record, and two changes to one record at once can't both land. The Tasks add-on needs this.
* An app connected with Tasks and no Memory gets the note levels you pick on the Allow screen, so its task tools work.
* Changing settings says "settings" in both of its lines.
* The readme links ai-with-me.com's terms of use under External services.

= 0.4.13 =
* Connect an AI app lists every app the first time you open it: ChatGPT, Claude, Claude Code, Codex, Gemini, Grok, Muse and Other, each with a one-line hint. Before, it showed only four.
* The Allow screen and the phone steps page load their styles and scripts the way WordPress expects.
* Uninstalling AI With Me also removes what each person last picked on the Allow screen.

= 0.4.12 =
* Publishing stays off for a newly connected app until you press "Let it publish" under Your AI apps, as the Allow screen says. Changing what an app may do never switches it on. If 0.4.11 switched an app's publishing on when you pressed Allow, this update switches it off. If you switched it on yourself, it stays on.
* Without the Memory add-on, the Memory tab says notes need it, links to it, and says to connect your app again once Memory is switched on.
* On Connect, the QR code's caption says when the steps page also has a Client ID ready to copy, and it no longer leaves its last word alone on a line.
* The "Changing settings" row and the Allow screen now say an app can switch AI With Me's own settings off, using the same word as the row and the Settings tab.
* Memory is one tab. With the Memory add-on, its team notes, skills and site changes are on the Memory tab, after your own notes. There's no separate Site memory tab.

= 0.4.11 =
* Each note under Memory says which app saved it, and says so when that app is no longer connected.
* The Features tab is now called Settings. Its switch for AI With Me's own settings is called Changing settings, and its button is Save settings.
* On Connect, the QR code's caption names the app you picked, and the app tabs change with the arrow keys, Home and End, as well as a click.
* Under Your AI apps, an app that signed in through Agent sign-in says so on its row, after the person it acts as.
* On a site that runs on SQLite, the More tab now says so, and says AI With Me works with SQLite as it does with MySQL and MariaDB.

= 0.4.10 =
* "Connected <date and time>" on each row under Your AI apps wraps like "Last used", so it never runs into the May do column.

= 0.4.9 =
* A row under Your AI apps that someone else connected says whose it is and who can reconnect it, by name: "Connected by Sam Lee. Only Sam Lee can reconnect it." Your own rows keep their Reconnect button.
* Your AI apps says why an app acts as someone: "Acts as: an app works as the person who connected it, so it can do only what they can."
* Every date on AI With Me's screens has one format, in your site's time zone, with the time and the zone named: Connected, Last used, notes, and the lists under More.
* Features says why Settings starts off: "Off until you tick it. Then, under Your AI apps, an administrator can let their own app switch AI With Me's features off."

= 0.4.8 =
* Muse's phone app can connect: your site now answers at /.well-known/poppy.json, where Muse looks before it signs in, instead of asking you for a Client ID.
* If Muse on your phone still asks for a Client ID, Connect an AI app gives you one to copy, below the address. So does the phone page its QR code opens.
* Each of your own rows under Your AI apps has Reconnect next to Disconnect. A row missing tools still says "Reconnect to add …".
* An app that may publish has "Stop publishing", for its own person or an administrator. "Let it publish" and "Stop publishing" each ask on the page first.
* Disconnect says what stays and how to come back: "Your notes stay. To connect again, use AI With Me in the app, or Connect an AI app."
* Every row says when it connected, and a note's date shows its time and time zone.

= 0.4.7 =
* Reconnect ends that app's connection, after asking on the page. Use AI With Me in the app and sign in again: the Allow screen lets you choose what it may do and which notes it sees. Only the person the app acts as can reconnect it.
* The Allow screen is the one place an app's access is chosen. Connect an AI app no longer shows role cards, and the next Allow screen starts from your last choice.
* Disconnect, Reconnect, Let it change settings and Undo ask their question on the page, not in a browser dialog, so they work with JavaScript off and in an AI's own browser.
* An app with several connections shows Reconnect once, on its newest row. Acts as says "you" for your own apps.
* On a new site, the Memory tab says "No notes yet." instead of "Your notes cannot be listed here."
* While a sign-in problem shows on the first screen, the line under it says "Fix the sign-in problem above first: no app can connect until then."
* The first-run picker says what Muse is: "Muse is Meta's AI app. In it: Connectors, then Add custom connector."

= 0.4.6 =
* The AI With Me page is in tabs, one per area: Connect an AI app, Your AI apps, Memory, Features and More, plus Site memory with the Memory add-on. Each tab has its own address and works without JavaScript. Connect opens first until you have an app.
* An app that acts as an administrator can switch AI With Me's own features off for you, once you turn that on next to the app under Your AI apps. It can never switch anything on, or touch publishing, other plugins or your settings, and every change is listed under More with an Undo.
* An AI agent's own connections, made through Agent sign-in, are marked as from outside, so they can never be given that switch or see its tools.
* AI With Me now works on WordPress sites that run on SQLite, such as WordPress Playground, as well as on MySQL and MariaDB.
* Your AI apps says who each app acts as by name and role, for example "Acts as aiwmadmin (Administrator)".
* Reconnect names the tools it adds, for example "Reconnect to add Site info and Set post terms".
* When Author is picked for you, its card says it is the lowest role that writes, with publishing off until you turn it on.
* When AI apps can't find how to sign in to your site, the Connect an AI app tab says so, and "How to fix it" gives the fix, including the one for CloudPanel.
* On the Plugins screen, AI With Me says what it does and links to Connect an AI app.
* Under Your AI apps, a row without a switch says why: "Publishing is off: only <person> can let it publish." on someone else's app, and for the settings switch, who can turn it on.
* Under More, "Undo a settings change by an AI" is always there for an administrator, and says "No changes yet" until an app changes something.
* The Memory tab counts your own notes and says that team notes and skills are counted in Site memory. Learn more says where your notes are kept, and mentions GitHub only once that add-on is active.

= 0.4.4 =
* Your AI apps explains itself to someone with no apps of their own: what Acts as means, who sees Let it publish, which rows can use notes, which tools a Reconnect adds, and what Undo lists. The preselected Author card no longer promises publishing.
* Publishing tells one story: it is its own switch, separate from May do, and only the person an app acts as can turn it on. Each app under Your AI apps says why it can't publish, and who can let it.
* The Memory card no longer says every app can read your notes, only the apps given memory when they connected, and a greyed Can see box says who can tick it.
* Plainer words on the Connect card and the Notes tab: an app connects as you, the apps that add connectors on the web first are named A to Z, and each feature says where its notes are kept.

= 0.4.2 =
* AI apps reach your site only through AI With Me, never through the MCP Adapter's own built-in server, which is now turned off. Every AI tool call goes through an app you allowed, with what you chose it may do.
* Each app in Your AI apps says whether it can publish, and only the person it acts as can let it publish.
* A row that differs says why: a greyed-out role is above what its person can do, and an app without notes was not given memory when it connected.
* The Connect card says what the MCP address is and what to check on the Allow screen.
* The sign-in add-on is called Agent sign-in everywhere.
* Just your site address: AI apps can find this site's AI With Me address from /.well-known/ai-catalog.json.
* Connect an AI app lists the apps A to Z, with Other last.

= 0.4.1 =
* Your AI apps works on a phone: each app's name, Disconnect links, May do and Can see stack in order, and the name no longer breaks into single letters. On a wide screen the name keeps its width too.
* A Can see box you cannot tick now looks switched off and says why, and unticking the last one explains that one must stay ticked instead of opening an error page.
* Connect an AI app now reminds you to check the Allow screen says you are signed in as yourself, and says what to do if a phone app asks for a Client ID: connect from your computer instead.

= 0.4.0 =
* AI With Me now has its own menu in the WordPress sidebar, with one page: Connect an AI app, Your AI apps, Memory, and More. The old Settings pages send you there.
* Connect an AI app: pick your app, copy the address, or scan a QR code on your phone. The steps for each app are on the page.
* The Allow screen says who is signing in ("Signed in as ...") and has a "Not you?" link that signs out and comes back to the same screen.
* The Allow screen lets you choose what the app may do: write drafts, publish its own posts, edit anything, or everything you can. You can change it later for each app, and it is enforced on every tool call. An app can never do more than you can.
* Your AI apps shows who each app acts as, with Disconnect and "Let it publish" beside it.
* The Allow screen now also shows what the app can see: Public notes (ticked) and Private notes (unticked). Each app in Your AI apps has its own Public and Private ticks, which save as you change them. An app that can see no notes can't be set by accident: pick at least one, or disconnect it.
* Team memory: when the memory add-on's Team is on, the Allow screen offers Team.
* For developers: an add-on can now keep site-owned records, owned by no one person, under its own approval on the Allow screen.
* Twelve fixes to the AI With Me page after a first-time-user review: one sidebar item with no submenu, a notes list that says when it can't list, and clearer steps for each app.

= 0.3.1 =
* Switching publishing off for the whole site now turns it off for every app, however the setting is changed, including from the command line. Switching it back on starts every app off again.
* Publish records are tidied daily: undone ones go, and the rest after 30 days. An app can unpublish only what it published in the last 30 days.

= 0.3.0 =
* Your AI app can now publish, schedule and unpublish your own posts, if you turn that on for it. Publishing is off for every app until you switch it on in AI With Me.
* WordPress still decides: an app can publish only if the person it signs in as may publish posts, so a contributor's app never can.
* Every publish is listed on AI With Me with an undo. An administrator can switch publishing off for the whole site.

= 0.2.2 =
* A stored note's id must be exactly a UUID. An id with a line break after it is now refused, as any other bad id is.

= 0.2.1 =
* Claude Code, Codex and other apps that run on your own computer can now connect. Before, your site refused them when they signed in.

= 0.2.0 =
* Changing or resetting your password now disconnects your AI apps; each one asks you to connect again.
* When your AI app is refused a change to a published post, it now gets the post's edit link to pass on to you.
* A category or tag list the plugin could not read is now left out, instead of answered as empty.
* Adds the storage that add-ons such as Memory use, and lets an administrator choose where each add-on keeps it.

= 0.1.1 =
* Requests to other web addresses name the plugin and its version, and never your site's address.
* Safer disconnects: if a database problem stops your site from fully disconnecting an app, you now get an error instead of a success message.
* Safer sign-in: a database problem during sign-in now shows as an error, and is never mistaken for an expired or unknown code.
* Clean-ups for the WordPress.org plugin directory.

= 0.1.0 =
* First release. Connect an AI app to your site, and let it write drafts for you to review. It reads posts and site details, writes and edits drafts, adds images, and sets categories and tags. It cannot publish, schedule or delete.
