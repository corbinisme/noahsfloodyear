# Single Content Sync

A simple way to export/import a node content with all entity references.

## Export content

Exports use the current content language and resolve referenced entities in the
language of their owning entity, using Drupal's normal language fallback when
that translation is unavailable. When exporting all translations, references in
each translation use that translation's language.

### Which entity references can be exported?

All entity types can be exported (core, contrib, custom).

You can extend or alter existing logic per entity type. See how to do this in the sections below.

### Can I extend/alter exporting of an entity type?

You can implement a custom event subscriber to subscribe to ExportEvent::class e.g.

```php
public static function getSubscribedEvents(): array {
  return [
    ExportEvent::class => ['onExport'],
  ];
}
```

Another option is to implement a custom plugin `SingleContentSyncBaseFieldsProcessor` where you can isolate your entity export/import logic into a single plugin.

Check out a few examples of existing plugins at `src/Plugin/SingleContentSyncBaseFieldsProcessor`.

### Can I extend/alter exporting of a field type?

You can implement a custom event subscriber to subscribe to ExportFieldEvent::class e.g.

```php
public static function getSubscribedEvents(): array {
  return [
    ExportFieldEvent::class => ['onFieldExport'],
  ];
}
```

Another option is to implement a custom plugin `SingleContentSyncFieldProcessor` where you can isolate your field export/import logic into a single plugin.

Check out a few examples of existing plugins at `src/Plugin/SingleContentSyncFieldProcessor`.

## Import content

At `/admin/content/import`, choose **All languages (import all translations)**
to preserve the languages in the exported file. Choose a specific language to
import the primary content and its references into that language. This applies
to pasted YAML, YAML uploads, and ZIP uploads. Existing entities are updated in
the selected translation, creating it if necessary. Translations in languages
that are not configured on the target site are skipped with an error message;
configured translations continue importing. If the primary language is
unavailable, an available translation becomes the primary payload. If no language in the file
is configured, existing content is left unchanged; new content uses the site's
default language with a warning so references can still be imported.

### Importing files

File imports accept configured local `public://` and `private://` destinations only.
The **Imported files** section in the module settings controls allowed extensions
for both remote downloads and ZIP assets. Executable extensions (including
intermediate extensions such as `file.php.jpg`), hidden paths, traversal and
symbolic links are rejected. PHP and HTML content is rejected after detecting
its MIME type from the bytes. Imported filename and MIME metadata are derived
from the destination and stored bytes, rather than trusted from YAML.

Remote downloads are disabled by default, including after updating an existing
installation. Run database updates and rebuild caches after updating the module.
To import YAML referencing files that are absent on the destination, configure
**Trusted file hosts** with the exact hostnames of source servers you control.
The importer permits HTTP(S) on standard ports, rejects credentials and
redirects, and limits each download to 50 MiB. A trusted host authorizes access
to that server, including its network address; do not add untrusted hosts.
Alternatively, export and import a ZIP containing the assets.

ZIP entry paths and extensions are checked before extraction. Asset MIME types
are checked before moving files to their destinations. The default extension
list covers common images, documents, audio, video and archives. Additional
formats such as SVG require an explicit settings change. These checks do not
provide malware scanning or establish that a file is authentic; exported YAML
is unsigned, so matching a filename or URL cannot prove its original name.

### Can I alter importing of an entity?

Similar to exporting, there's an `ImportEvent` which
could be subscribed to alter the imported entity before it's saved.

For fields the event is `ImportFieldEvent`.

### Can I import my content on deploy?

Yes! Please use the importer service and hook_update_N or similar to do it.

```php
function example_update_11001() {
  $file_path = \Drupal::service('extension.list.module')
    ->getPath('example') . '/assets/homepage.yml';

  \Drupal::service('single_content_sync.importer')
    ->importFromFile($file_path);
}
```

If you would like to import content from a generated zip file,
use the following code:

```php
function example_update_11001() {
  $file_path = \Drupal::service('extension.list.module')
    ->getPath('example') . '/assets/homepage.zip';

  \Drupal::service('single_content_sync.importer')
    ->importFromZip($file_path);
}
```

Find more details here:

https://www.drupal.org/docs/extending-drupal/contributed-modules/contributed-module-documentation/single-content-sync/importing-content#s-importing-content-on-deploy.

## Drush commands

You can use Drush commands to export and import your content.

### Export

To export content you can use `drush content:export`. By default, the command will export all entities of type `Node` at the following location: `DRUPAL_ROOT/scs-export`.
You can customize the execution of the command by passing it some parameters and options.
The first parameter will change the entity types being exported (e.g. `taxonomy_term`, `block_content`, etc.).
The second parameter will specify an output path from DRUPAL_ROOT.
For example: `drush content:export block_content ./export-folder` will export all entities of type `block_content` in the `DRUPAL_ROOT/export-folder` directory (if the export-folder directory does not exist, a new one will be created).

The following options can also be passed to the command:

-   `--translate` if used, the export will also contain the translated content
-   `--assets` if used, the export will also contain all necessary assets
-   `--all-content` if used, the export will contain all entities of all entity types
-   `--dry-run` if used, the terminal will show an example output without performing the export
-   `--bundle` if used, all entities of specific type and bundle will be exported. if `--all-content` is used, it will take priority over this option.
-   `--entities` if used, only the entities passed (using entity id or uuid) will be in the export. Usage: `drush content:export --entities="1,4,7"`. if `--all-content` is used, it will take priority over this option.

### Import

To import content you can use `drush content:import`. The import command requires a `path` parameter to import content from.
The `path` parameter is a relative path to the DRUPAL_ROOT folder.
For example: `drush content:import export-folder/content-bulk-export.zip` will import the contents of a zip folder in the following location `DRUPAL_ROOT/export-folder/content-bulk-export.zip`.

## Documentation

Check out the guide to see the module’s overview and the guidelines for using it

https://www.drupal.org/docs/contributed-modules/single-content-sync
