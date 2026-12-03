# Permanent Tourist: Flickr shortcodes

Shows images from the old Flickr archive with the `[pt_flickr]` shortcode, and converts those shortcodes to image blocks.

## The shortcode

`[pt_flickr id="2495595202"]` shows the image file whose name starts with the Flickr image ID. The file is looked for in the uploads folder and up to two folders below it (such as `flickr/2068/` or `2019/01/`). The resulting HTML is cached in a transient for a year; saving a post clears the cache for its shortcodes.

| Attribute | Use |
| --- | --- |
| `id` | The Flickr image ID. |
| `align` | `left`, `center`, `right`, `wide` or `full`. |
| `caption` | Shown under the image, and used as its alt text. |
| `title`, `label` | Used as the caption when converting, if there is no `caption`. |
| `tags`, `number` | Without an `id`: a grid of up to `number` posts with any of these tags (comma-separated), using the theme's `partials/grid500` template part. |
| `size` | Not used. |

The older `[pt-flickr]` shortcode (with a hyphen), which shows the featured image of the post whose slug is the ID, is also still supported.

## Converting shortcodes to image blocks

Each shortcode is replaced by an image block, and the image is added to the media library unless it's already there.

- The caption is the shortcode's `caption`, `label` or `title`, whichever is the first to be set. It is also the image's alt text.
- The alignment comes from `align` (`centre` is read as `center`). An image aligned left or right is wrapped in a group block, so that it floats within the content width.

Only a shortcode which is the whole content of a block (usually a Shortcode block) is converted. These are skipped:

- shortcodes in posts which don't contain any blocks yet
- shortcodes with an invalid image ID
- tag lists

### Tools page

**Tools > Flickr shortcodes** lists every shortcode with its status. The selected ones are converted one at a time, and a preview of each converted image is shown in the list. It needs the `edit_others_posts` capability.

### WP-CLI

```sh
wp mhm flickr list [<post-id>...] [--status=<status>] [--format=table|csv|json|yaml|count]
wp mhm flickr convert [<post-id>...] [--dry-run] [--limit=<number>]
```

`--dry-run` makes every check (the image file, its type, an existing media library entry, whether the shortcode can be replaced) without saving anything. The statuses are `ready`, `classic`, `not_standalone`, `tags` and `invalid`.

## REST API

`POST /wp-json/pt-flickr/v1/convert`, with `post_id` and the shortcode's `attributes`, converts one shortcode. It needs the `edit_post` capability for that post and `upload_files`. It returns the media library entry's `attachment_id` and a `thumbnail_url`.

## Uninstall

The plugin stores nothing apart from the cached shortcode HTML, in transients starting with `pt_flickr_v2_`, which expire by themselves.
