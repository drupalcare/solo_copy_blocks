# Solo Copy Blocks

Copies the block layout of your default theme into the
[Solo](https://www.drupal.org/project/solo) theme, for example when you move
from W3CSS Theme.

## Requirements

- Drupal 10.1 or later, 11 or 12.
- The Solo theme, installed. Solo 2 needs Drupal 11.3 or later; on Drupal 10
  use Solo 1.

## Installation

`drush` needs Drush 13; without it, enable the module on the Extend page.

```
composer require drupal/solo_copy_blocks
drush en solo_copy_blocks
```

## Use

1. Keep your previous theme as the default theme and install Solo without
   making it the default.
2. Open Configuration, System, "Copy Blocks to Solo Theme"
   (`/admin/config/system/solo-copy-blocks`). You need the "Administer themes"
   permission.
3. Select "Copy Blocks". The next step shows how many Solo blocks will be
   deleted and how many will be copied.
4. Select "Delete and copy blocks", or "Cancel".

**Copying replaces Solo's blocks.** Every block placed in the Solo theme is
deleted and replaced by the copies. This cannot be undone. If Solo is the
default theme, or the default theme has no blocks, the module refuses and
deletes nothing. If the default theme or the blocks change while the
confirmation is open, nothing is deleted and you are asked to confirm again.

Releases 1.0.0 to 1.0.3 did not refuse: with Solo as the default theme they
deleted every Solo block and copied none back. Blocks lost that way can only be
restored from a backup or a configuration export.

## Maintainer

[flashwebcenter](https://www.drupal.org/u/flashwebcenter)
