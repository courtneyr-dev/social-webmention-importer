=== Social Webmention Importer ===
Contributors: courane01
Tags: webmention, indieweb, comments, social, import
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import public X/Twitter and LinkedIn responses into a post's conversation.

== Description ==

Paste public X/Twitter and LinkedIn post URLs, review the extracted author, avatar, and text, and import the responses into a post's conversation.

This is a companion to the Webmention plugin, which must be active: https://wordpress.org/plugins/webmention/

== Changelog ==

### 0.7.1

* **Import results.** If WordPress can’t save a comment, the report now marks that row as failed. It used to say the comment was waiting for moderation. [Review and import responses](https://github.com/courtneyr-dev/social-webmention-importer/blob/main/README.md#usage).

### 0.7.0

* **Eligible posts.** Import, refresh and the post picker now agree on which posts can receive responses. The importer checks for Webmention support and falls back to posts and pages if no post type declares it.
* **Existing replies.** The importer updates only comments it created on the same post. Replies from other tools appear as “Stored by another importer” and stay unchecked. Their text and moderation status stay intact.

[Full Social Webmention Importer changelog](https://github.com/courtneyr-dev/social-webmention-importer/blob/main/CHANGELOG.md)
