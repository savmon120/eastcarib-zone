Views reference field
=====================

INTRODUCTION
------------
The views reference field works the same way as any Entity Reference field
except that the entity it targets is a View. You can target a view using the
entity reference field but you cannot select a particular View display. The
views reference field enables you to select a display ID.


REQUIREMENTS
------------
You will need the `views` module to be enabled.

INSTALLATION
------------
Install the module as usual
Or use:
/*****  Composer *****/
Although views reference does not need composer, if you install using composer
then use the following:

From the drupal root directory of your install:
```
composer require drupal/viewsreference
```

CONFIGURATION
-------------
In any entity in the manage fields tab:
when adding new fields a 'Views reference' field will now be available

After adding a 'Views reference' field it is possible to change the following
additional settings:
- View display plugins to allow - for each field instance the available display
  plugins can be limited.
- Hide available settings - modules are ables to add settings to the view
  reference fields. For each field instance the available settings can be
  hidden.

WORKING WITH THE FIELD IN CODE
------------------------------
A views reference field item stores three properties:
- `target_id` - the machine name of the view.
- `display_id` - the machine name of the display.
- `data` - a PHP serialized array of the setting plugin values, keyed by
  plugin ID. The module provides `argument`, `title`, `header`, `limit`,
  `offset` and `pager`; other modules can add their own.

The `data` property is a serialized string, not an array, so decode it when
reading:
```php
use Drupal\Component\Serialization\PhpSerialize;

$item = $entity->get('field_my_view')->first();
$settings = $item->data ? PhpSerialize::decode($item->data) : [];
$argument = $settings['argument'] ?? NULL;
```

And encode it when writing:
```php
use Drupal\Component\Serialization\PhpSerialize;

$entity->set('field_my_view', [
  'target_id' => 'my_view',
  'display_id' => 'block_1',
  'data' => PhpSerialize::encode([
    'argument' => '40/12',
    'title' => 1,
    'pager' => 'mini',
  ]),
]);
```

This differs from 1.x, where `argument` and `title` were separate properties.
The stored properties above are part of the 2.x API and will not change within
2.x.

API AND BACKWARDS COMPATIBILITY
-------------------------------
The following are the supported API of the 2.x branch and will not change in a
backwards incompatible way within 2.x:
- `\Drupal\viewsreference\Plugin\ViewsReferenceSettingInterface` and the
  `ViewsReferenceSetting` attribute and annotation, for modules that provide
  their own setting plugins.
- `\Drupal\viewsreference\ViewsReferenceCompressionInterface`.
- The service IDs `plugin.manager.viewsreference.setting` and
  `viewsreference.compression`.
- `hook_viewsreference_viewsreference_setting_info_alter()`, documented in
  `viewsreference.api.php`.
- The plugin IDs of the field type, formatters, widgets and setting plugins.
- The stored field properties described above, the field settings and the
  config schema.
- The `viewsreference--view-title.html.twig` and
  `viewsreference--lazy-builder-loading.html.twig` templates and their
  variables.

All other classes are marked `@internal`, or are hook implementations, and can
change in any release. If you extend one of them, please open an issue
describing what you need so a supported extension point can be considered.

MAINTAINERS
-----------
Current maintainers:

 * Kent Shelley (New Zeal) - https://www.drupal.org/u/new-zeal
 * Joe Kersey (joekers) - https://www.drupal.org/u/joekers
 * Sean Blommaert (seanB) - https://www.drupal.org/u/seanb
