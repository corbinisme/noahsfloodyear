# Content Import

Create or update nodes of any content type in bulk from a CSV file.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/contentimport).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/contentimport).


## Table of contents

- Requirements
- Installation
- Configuration
- Usage
- Column formats
- Security notes
- Upgrading from 10.0.x
- Maintainers


## Requirements

- Drupal 10.3 or later, or Drupal 11.
- Core modules: File, Filter, Node and User. Taxonomy, Image, Datetime,
  Path and Options are used when your content type has those field types.
- Optional: [Geolocation](https://www.drupal.org/project/geolocation) and
  [Geofield](https://www.drupal.org/project/geofield) fields are supported.


## Installation

Install as you would normally install a contributed Drupal module. For further
information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```
composer require drupal/contentimport
drush en contentimport
```


## Configuration

1. The import page needs the **Administer site configuration** permission
   (`administer site configuration`). Grant it only to trusted roles.
2. Importing users also need the normal node permissions (for example
   *Article: Create new content* or *Article: Edit any content*). Node access
   is checked for every row.


## Usage

1. Go to *Administration » Configuration » Content authoring » Content Import*
   (`/admin/config/content/contentimport`).
2. Choose the content type and the import type:
   - **Create new content**: a `title` column is required.
   - **Update existing content**: a `nodeid` column is required. Only nodes of
     the selected content type can be updated. Empty cells clear the field.
3. Click **Download sample CSV** to get a header row with every supported
   column.
4. Choose the text format for formatted text fields. Only formats you may use
   are listed.
5. Upload the CSV file (comma separated, UTF-8, first row = machine names) and
   click **Import**. Rows are processed in a batch, 25 at a time.
6. When the import finishes you are taken to the content overview. Rows that
   failed are reported with their row number and logged under
   *Reports » Recent log messages* (type `contentimport`).


## Column formats

| Column / field type      | Format                                                                 |
|--------------------------|------------------------------------------------------------------------|
| `title`                  | Node title. Required when creating.                                    |
| `nodeid`                 | Node ID to update. Required when updating.                             |
| `langcode`               | An enabled language code. Defaults to the site default language. When updating, a different language updates or adds that translation. |
| `author`                 | Username of the author. Defaults to the importing user.               |
| `status`                 | `1`, `yes`, `on`, `true` = published; anything else unpublished.       |
| `path`                   | URL alias, for example `/about-us` (Path module).                      |
| Text (formatted)         | HTML or text; saved with the text format chosen on the form.           |
| Boolean                  | `1`, `yes`, `on` or `true` to check; anything else unchecks.           |
| Date                     | Any format PHP understands, for example `2025-03-15` or `03/15/2025 14:30`. Date and time values are read in your time zone. |
| Timestamp                | A Unix timestamp or a date string.                                     |
| List (text/integer/float)| Comma separated allowed values: `mango,banana`.                        |
| Image                    | File name only, for example `photo.jpg`. Upload images to `public://<content_type>/images/` first. |
| Taxonomy reference       | One target vocabulary: `apple, orange`. Several target vocabularies: `fruits:apple, orange`. Missing terms are created in that vocabulary; vocabularies are never created. |
| User reference           | Comma separated emails or usernames. See *Security notes*.             |
| Content reference        | Node titles separated by colons: `Title one:Title two`.               |
| Other references         | Comma separated entity IDs.                                            |
| Geolocation / Geofield   | `lat,lng`; several values separated by `;`: `12.97,77.59;13.08,80.27`. |
| Paragraphs               | Not supported; the column is skipped with a warning.                   |

Every row is validated with the entity's constraints before it is saved.


## Security notes

- The sample CSV is generated on request; nothing is written to the public
  files directory. The uploaded CSV is stored as a temporary file and deleted
  after the import.
- Missing users are created only when **Create missing users referenced by
  email** is checked, only for users with *Administer users*, and always as
  blocked accounts.
- Text is saved only with formats the importing user is allowed to use, and
  only with formats the field allows.
- Image values must be plain file names inside
  `public://<content_type>/images/`.


## Upgrading from 10.0.x

The 11.0.x branch requires Drupal 10.3 or later and changes behavior:

- The log file `sites/default/files/contentimportlog.txt` and the generated
  `sites/default/files/<type>.csv` files are no longer created. Results are
  shown after the import and logged with the Drupal logger. You can delete
  the old files.
- Text is no longer forced to Full HTML; choose the format on the form.
- Vocabularies are no longer created from CSV data, and users are no longer
  created unless you opt in (see above).
- `langcode` is optional (defaults to the site language), and `nodeid` is the
  only required column when updating.
- Summaries of *Text (formatted, long, with summary)* fields are no longer
  generated from the first 100 characters.
- The global helper functions in `contentimport.module` (`get_fields()`,
  `import_node()`, `get_term_reference()` and others) were removed. Use the
  `contentimport.importer` service instead.


## Maintainers

- Dhayanandan Kunjithapatham - [dhayanandan_k](https://www.drupal.org/u/dhayanandan_k)
- revathi.b
- suresh.senthatti
- saurabh-2k17
