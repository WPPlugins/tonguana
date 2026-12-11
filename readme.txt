=== Tonguana ===
Contributors: shahidsstute
Tags: multilingual, translation, language switcher, hreflang, woocommerce
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multilingual pages, posts and products, with every translation kept in your own database. No limits on languages or words, and no per-word fees.

== Description ==

Tonguana turns one WordPress site into a site in several languages. Each translation is an ordinary WordPress page, post, product or category, linked to its other languages, so your theme, WooCommerce, search and caching plugins work with it as they are.

Website and documentation: [tonguana.com](https://tonguana.com/)

**Free, with no limits on languages, words, posts or products**

* **Language URLs.** French pages live at example.com/fr/. Your default language keeps its URLs, so nothing you have already published moves.
* **Translate any content.** Posts, pages, products and your own post types, plus categories, tags and product categories. Add a translation from the page list in one click.
* **Language switcher.** As a block, a menu item, a shortcode or a theme function. It is accessible: a labelled navigation region, each language name announced in its own language, and the current language marked for screen readers.
* **hreflang for search engines.** Every page tells Google about its other languages, the way Google asks for it.
* **Works with Yoast SEO and Rank Math.** Each translation keeps its own SEO title, description and social fields. Their XML sitemaps list every language, with hreflang links between translations. Social previews get the right `og:locale`.
* **Translate side by side.** The original and your translation, passage by passage, with images' alt text and button labels included. Edit the original later and the changed passages are highlighted for you.
* **Machine translation with your own account.** Fill a page or product in one click with DeepL, Google Cloud Translation, or the AI provider you connected in WordPress (Claude, Gemini, OpenAI…). You pay the service directly; Tonguana adds no fees or word limits.
* **Translation coverage.** See what percentage of each content type is translated into each language, with a summary on your dashboard. Jump to exactly what's missing, or to translations whose original changed since. See how many characters you sent to each machine translation service each month, with an estimated cost.
* **Private by default.** The language is always in the URL, so no cookie is ever set. Nothing is sent to another service until you choose a machine translation service, and then only the pages you choose to translate. Every request is listed (without its text) on Languages → Machine translation. Suggested text is added to your privacy policy guide.
* **Accessibility checks.** Languages → Accessibility checks that every language's pages tell screen readers which language they are in, that language links are not just flags, and that image descriptions (alt text) were translated.
* **Suggest the visitor's language (optional).** A small link offers the page in the visitor's browser language when a translation exists. Visitors are never redirected, and no cookie is set.
* **Your theme in each language.** WordPress, theme and plugin text appears in the visitor's language, right-to-left languages included. The WordPress translation files are installed for you when you add a language.
* **Menus per language,** for classic and block themes, plus the site title, tagline and any text your theme registers.
* **Fast.** A page and all its translations load in two database queries, however large your catalog. Performance budgets are checked automatically on 10,000 products in 5 languages.
* **WooCommerce, included free.** Translate a product in one click: it starts as a full copy, variations included. Prices, SKU, stock, weight, images and linked products stay the same in every language, whichever one you edit. Stock is shared, so a sale in French lowers it in English too. Shop, cart, checkout and account pages each have their own language, the cart follows the shopper's language, and orders and customer emails are in the language the order was placed in. Works with High-Performance Order Storage and with the cart and checkout blocks.
* **Switch from WPML, Polylang or TranslatePress in one click.** Languages → Import brings over your languages, which posts, pages, products and categories are translations of each other, your translated site title and your menus per language, and your addresses stay the same. From TranslatePress, each language gets its own page built from your existing translations.
* **Elementor, included free.** Pages built with Elementor are translated passage by passage too: headings, text, buttons, tabs, accordions and lists, for classic widgets and Elementor 4 elements. Links to your own pages point to their translations, and there is a Language switcher widget. With Elementor Pro, headers, footers and popups appear in the visitor's language too.
* **Divi, included free.** Divi 4 and Divi 5 pages are translated passage by passage, with buttons and links pointing to your translated pages.
* **Bricks, included free.** Bricks pages and templates are translated passage by passage, and your headers, footers and popups appear in the visitor's language.
* **Beaver Builder, included free.** Pages built with Beaver Builder are translated passage by passage: headings, text, buttons and the rows of repeating modules, with links to your own pages pointing to their translations.
* **Custom fields.** Each ACF field gets a Translation setting: translate it, copy it to every language, or point it at the translated post or category.
* **Headless and developer friendly.** The REST API filters by language and shows each item's translations, and WP-CLI commands manage languages and translations. Page caches (WP Rocket, LiteSpeed Cache, W3 Total Cache) are emptied for the right pages when translations change.

Translations stay in your WordPress database. Nothing is sent to an outside service unless you choose a machine translation service.

== Installation ==

1. Install and activate Tonguana.
2. Go to **Languages**, and add the language your existing content is written in first. It becomes the default language.
3. Add the other languages you want.
4. In **Pages** or **Posts**, click **+FR** (or another language) next to any item to write its translation.
5. Add the **Language switcher** block to your header, or add "Language switcher" to a menu under Appearance → Menus.

== Frequently Asked Questions ==

= Do I have to tag all my existing content? =

No. Content without a language counts as your default language, so your site keeps working the moment you activate the plugin.

= How do product attributes work across languages? =

Global attributes (Products → Attributes) keep the same terms in every language, so filters, variations and stock stay the same everywhere. Translate the attribute's name on Languages → Strings, and each term's name on its edit screen. Custom attributes on a product can be renamed in each translation ("Small | Large" → "Petit | Grand"). Values are matched by position. Add attributes and variations to the product in your default language; translations follow.

= Which machine translation services work? =

DeepL and Google Cloud Translation with your API key (Languages → Machine translation), and any AI provider connected under Settings → Connectors (WordPress 7.0+), such as Anthropic's Claude, Google's Gemini or OpenAI. Your content is sent only to the service you choose, and only when you click "Fill".

= Do visitors get redirected to their browser's language? =

No. Redirects confuse search engines and break shared links. You can turn on a small, dismissible suggestion instead: Languages → Settings.

= Can two translations use the same URL slug? =

Yes. /about/ and /fr/about/ can both use the slug "about".

= Does it work without pretty permalinks? =

Yes. Languages are then added as ?lang=fr.

= For developers =

* `tonguana_switcher( $options )` prints the switcher.
* `tonguana_current()` returns the current language code.
* `tonguana_translation( $post_id, $lang )` returns a translation's id.
* `tonguana_register_string()` and `tonguana_string()` make your own text translatable.
* `new WP_Query( array( 'lang' => 'fr' ) )` queries one language, and `'lang' => 'all'` queries every language.

== Screenshots ==

1. A page in French, with the language switcher. Each language has its own address, such as /fr/.
2. The Translate screen: the original and its translation side by side, passage by passage.
3. The page list shows each page's languages, with one-click links to add a translation.
4. Add languages, choose the default, and set their names and order.
5. Coverage: how much of each content type is translated into each language, with links to what is missing.
6. Machine translation with your own DeepL, Google Cloud Translation or AI provider account.

== External services ==

Tonguana works without any outside service. It contacts the services below only in the situations described.

**DeepL API** (machine translation). Used only if you choose DeepL on Languages → Machine translation and click "Translate automatically" (or run `wp tonguana translate`). The passages of that page that have no translation yet are sent to api.deepl.com (or api-free.deepl.com for free keys), with your API key. Nothing about your visitors is sent. [Terms](https://www.deepl.com/en/pro-license) · [Privacy policy](https://www.deepl.com/en/privacy)

**Google Cloud Translation API** (machine translation). Used only if you choose Google Cloud Translation and translate a page, as above. The passages are sent to translation.googleapis.com with your API key. [Terms](https://cloud.google.com/terms) · [Privacy policy](https://policies.google.com/privacy)

**AI providers connected in WordPress** (machine translation). Used only if you choose "WordPress AI" and translate a page. The passages are sent, through WordPress's own AI client, to the provider you connected under Settings → Connectors (for example Anthropic, Google or OpenAI), under that provider's terms and privacy policy.

**WordPress.org translations.** When you add a language, WordPress's own language pack for it is downloaded from WordPress.org, as on Settings → General. Only the language's locale is sent. [Privacy policy](https://wordpress.org/about/privacy/)

Each request to a translation service is listed, without its text, on Languages → Machine translation.

== Changelog ==

= 1.0.2 =
* Version number update; no changes to features.

= 1.0.1 =
* Every feature in the plugin works without any add-on. A domain per language is now provided entirely by the separate Tonguana Pro plugin; Tonguana offers general URL filters that any plugin can use.
* Security: "Add translation" links carry a nonce, and new content is only linked to an original you may edit.
* Security: form input and the request address are sanitized as soon as they are read; translated passages are cleaned before any filter receives them.
* Security: the public translations endpoint only lists terms of public taxonomies.
* Scripts and styles are loaded through WordPress's enqueue functions.
* Settings messages are no longer passed in the page address.

= 1.0.0 =
First release.

* Languages: unlimited languages, language URLs (/fr/), right-to-left languages, a language switcher (block, menu item, shortcode, function), hreflang, menus and site strings per language.
* Translation: posts, pages, custom post types, categories and tags; a side-by-side Translate screen; machine translation with your own DeepL, Google Cloud Translation or WordPress AI account; changed passages flagged as out of date.
* SEO: multilingual sitemaps (WordPress, Yoast SEO, Rank Math), og:locale alternates, translated SEO fields.
* WooCommerce: product translations with shared stock and data, variations, attributes, shop pages, cart and checkout per language, orders and customer emails in the customer's language, HPOS support.
* Page builders and fields: Elementor (including Elementor Pro templates), Divi, Bricks, Beaver Builder, ACF.
* Import from WPML, Polylang and TranslatePress.
* REST API and WP-CLI support; page caches emptied for the right pages when translations change.
* Coverage dashboard, accessibility checks, and a log of everything sent to translation services. No cookies.
