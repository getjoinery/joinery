# Joinery Blog

Blog posts, tags, visitor comments and an RSS feed. Off until an admin activates the plugin and turns on `blog_active`.

## Never press Uninstall

The plugin owns the `pst_posts` and `cmt_comments` tables. Uninstall drops a plugin's tables and deletes its settings, so it deletes every post and comment on the site. To take the blog away, deactivate the plugin (or turn off `blog_active`): everything is kept, and activating it again brings the blog back as it was.

## What it owns

| Piece | Where |
|---|---|
| Models | `data/`: `Post` (`pst_`), `Comment` (`cmt_`) |
| Public pages | the `blog` area (plugin.json `areas`), routed in the plugin's `serve.php` and answering at the area's word: the listing at `/blog`, a tag's posts at `/blog/tag/{tag}`, a post at `/blog/post/{slug}` and the feed at `/blog/rss20_feed`. The post page is held to `blog_active` |
| Views and logic | `views/blog.php`, `views/post.php`, `views/rss20_feed.php`; `logic/blog_logic.php`, `logic/post_logic.php` |
| Post admin | `/plugins/joinery_blog/admin/admin_posts` and the pages it links to (`admin_post`, `admin_post_edit`, `admin_post_permanent_delete`) |
| Comment admin | `/plugins/joinery_blog/admin/admin_comments` (`admin_comment`, `admin_comment_edit`) |
| Admin menu | Blog, with Posts and Comments under it, shown while `blog_active` is on |
| Settings | the plugin's settings tab, group Blog: `blog_active`, `comments_active`, `comments_unregistered_users`, `show_comments`, `use_captcha_comments`, `default_comment_status`, `blog_footer_text` (all `legacy_core`, keeping their names and stored values) |
| Signals | `post.published` (a post first gets a publish time, or is published again after being taken down), `comment.posted` |

## Addresses

Every link to a blog page is built from the area, never written as `/blog`, since an admin may give the area another word:

| Link | Call |
|---|---|
| A post | `$post->get_url()` (`Post::$url_area`) |
| A tag's listing | `Post::tagUrl($tag)`; the posts are `new MultiPost(array('tag' => $tag) + Post::public_list_options())`. A tag with no post to list is not found, and `Post::tagsWithPosts($tags)` leaves it out of the tags a page links |
| The listing | `PluginAreas::pagePath('joinery_blog', 'blog', 'blog')` |
| The feed | `PluginAreas::pagePath('joinery_blog', 'blog', 'rss20_feed')` |

A site that has posts and `blog_active` on, but not the plugin, has it installed (from its upgrade source when the files are missing) and switched on by the same one-time step after its next sync (`PluginAddressMoves::ADOPT`). A site that switched the blog off is left alone.

Posts and the feed once answered at `/post/{slug}` and `/rss20_feed`. When the plugin is active, `PluginAddressMoves` writes a 301 row in `url_urls` from each of those to its address under the blog word, once, for the posts there were then, and switches `urls_active` on. A row an admin already made for one of those addresses is left alone.

## Comments

Members may comment while `comments_active` is on, and visitors too while `comments_unregistered_users` is; a visitor answers the anti-spam question and, where the site has captcha keys, a captcha. A member's account, or a visitor's network (an IPv4 address, an IPv6 /64), may leave three comments in a minute (`Comment::LIMIT`, `LIMIT_SECONDS`); a fourth is refused in its form, with the text still there. The name on a comment is the one typed with it, so the comment admin pages show the account it was sent from beside it.

## How it plugs into core

| Core page or moment | Extension point | Registered in |
|---|---|---|
| Homepage choice | `SiteLinkRegistry` (`homepage`): "Blog homepage" | `JoineryBlogSiteLinks::homepage` (`contracts.site_link`) |
| 404 page suggestions | `SiteLinkRegistry` (`suggested_page`) | `JoineryBlogSiteLinks::suggestedPage` (`contracts.site_link`) |
| Tier-gated content | `contracts.tier_gated_content` (`Posts`) | `plugin.json` |
| Photos | `contracts.entity_photo` (`post`) | `plugin.json` |
| SEO and the sitemap | The `post` entry under `contracts.seo_entity` | `plugin.json`, so the type is known on the command line too |
| Site directory | lists the blog while `MultiPost` exists and `blog_active` is on | core `views/site-directory.php` |

Each offer is null while `blog_active` is off. A homepage set to the blog renders the listing at `/`; with the plugin off or `blog_active` off, `/` is the welcome page.

## Themes

A theme with its own blog pages keeps them at `theme/{theme}/plugins/joinery_blog/views/blog.php` and `post.php`, loads the logic with `PathHelper::getThemeFilePath('blog_logic.php', 'logic', 'system', null, 'joinery_blog', false)`, and declares `"requires_plugins": ["joinery_blog"]` in `theme.json`. See [Theme Integration Instructions](../../../docs/theme_integration_instructions.md#integrating-blog-and-post-pages).

## Tests

- `tests/blog_wiring_test.php`: core has none of the blog; with the plugin on, the four addresses route to its views, posts and tags link under the word, the registries and menu rows are there, and the listing is offered as a homepage; with it off, nothing answers and the homepage is the welcome page.
- `tests/blog_forwarding_test.php`: the forwarding rows for old post and feed addresses, written once, leaving an admin's row alone.
- `tests/blog_text_test.php`: comments and names are kept as typed and escaped on every post page, a refused comment comes back in its form with the message and what was typed, a fourth comment in a minute is refused, the admin pages show the account behind a name, and the feed is well-formed XML whatever is typed.
