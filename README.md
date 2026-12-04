# City of Helsinki - KYMP Drupal project

KYMP, short for Kaupunkiympäristö ja liikenne, also formerly known only as Liikenne is a site that contains information
about the city, its development, and transportation.

## Environments
Env | Branch | URL
--- |--------| ---
local | dev    | http://helfi-kymp.docker.so/
production | main | https://hel.fi/fi/kaupunkiymparisto-ja-liikenne

## Requirements
You need to have these applications installed to operate on all environments:

- [Docker](https://github.com/druidfi/guidelines/blob/master/docs/docker.md)
- [Stonehenge](https://github.com/druidfi/stonehenge)

## Create and start the environment
To install Drupal from scratch using existing configuration:

``
$ make new
``

To sync database from testing environment:

``
$ make fresh
``

## Login to Drupal container
This will log you inside the app container:

```
$ make shell
```

## Docker compose profiles
Modify the value of `COMPOSE_PROFILES` environment variable from `.env` file or start the project with `COMPOSE_RROFILES=your-profiles make up`.

### Available profiles:
- `search`
- `queue`

## Instance specific features

### Custom node types

#### District (district)
A content type that includes a node for every district and subdistrict in Helsinki. The page layout closely follows the
standard page layout. Each district can be either a main district or a subdistrict, depending on the contents of the
Subdistricts (`field_subdistricts`) field on the node. The content was initially created automatically from Helsinki
city districts and subdistricts and is manually adjusted over time.

#### Project (project)

A custom content type for the KYMP instance, closely related to the [district](#district-district) content type. Each
project is associated with an district via the entity reference field Project District (field_project_district).
Projects can be categorized in various ways and follow a layout similar to the standard page. Projects can be searched
using the [District and Project Search](#district-and-project-search-district_and_project_search).

### Custom blocks

#### Subdistrict block
A block in the sidebar of pages with the content type [district](#district-district) lists subdistricts related to the
viewed district. The logic for this block is located in the custom module [`helfi_kymp_content`](https://github.com/City-of-Helsinki/drupal-helfi-kymp/tree/dev/public/modules/custom/helfi_kymp_content).

- **Module:** part of helfi_kymp_content

#### Vehicle Removal search
Lists active parking-restriction signs sourced from the City of Helsinki MobileNote API. Residents use it to check
whether a vehicle is at risk of being towed because of upcoming road works, events, or similar temporary restrictions.
Residents can subscribe to [hakuvahti](https://github.com/City-of-Helsinki/drupal-module-helfi-hakuvahti) to receive
notifications about new signs.

- **Module:** helfi_kymp_content
- **Address API:** https://paikkatietohaku.api.hel.fi/v1/address/ is used to enrich each sign with the nearby street names
- **ElasticSearch:** `mobilenote_data` (sign data) and `paikkatieto_street_names` (autocomplete) indexes
- **React:** hdbt/vehicle-removal-search

MobileNote data is not stored in the Drupal database. `MobileNoteDataService` fetches features from the WFS API and
the `mobilenote_data_source` search_api datasource exposes the items to the `mobilenote_data` index. To use the WFS API you need
login information that can be obtained from keyvault (https://portal.azure.com) or from a testing server pod writing `env | grep -i WFS_ && env | grep -i paikkatietohaku`. Then you need to assign them to the following variables on your local.settings.php file:
```
$config['helfi_kymp_content.settings']['wfs_url'] = [URL]
$config['helfi_kymp_content.settings']['wfs_username'] = [USERNAME]
$config['helfi_kymp_content.settings']['wfs_password'] = [PASSWORD]
$config['helfi_kymp_content.settings']['address_api_key'] = [KEY]
```

Indexing the MobileNote data is very slow so it is recommended to index only some of the data if needed for testing and the index is empty.

The index keeps signs for 12 months after they have ended, for features that use past signs. The search (the React
app and `/api/v1/mobilenote`) shows only signs whose `valid_to` is at most a day ago. New Hakuvahti subscriptions save
the same query.

Cron (`MobileNoteCronHooks`) syncs the tracking hourly; the `search-index` cron script does the actual indexing.
- New and updated signs are tracked right away.
- Ended signs that are not tracked yet, such as the 12 months of history after the upgrade that added the retention,
  are tracked in chunks of 250. A chunk is added only when nothing is waiting to be indexed and the run has no new or
  updated signs. Indexing a sign takes about a second, because of the address and parking zone lookups, so this keeps
  new signs from waiting behind the history.
- Signs whose `valid_to` is before the 12-month retention period are deleted from the index, 100 per run.

The street-name filter in the React app autocompletes against the `paikkatieto_street_names` index. The index is
populated by the `paikkatieto_street_name_source` datasource. The index changes rarely, so it is re-synced by cron
on a slow cadence and manual rebuilds are seldom needed.

##### Manual indexing
Run inside the app container (`make shell`):

```sh
drush sapi-r mobilenote_data;          drush sapi-i mobilenote_data
drush sapi-c paikkatieto_street_names; drush sapi-i paikkatieto_street_names
```

Re-indexing `mobilenote_data` takes about two hours, and new signs wait behind it, so do it off-peak. The same applies
to anything that tracks the whole datasource at once: creating the index (a fresh install), re-enabling it, or
`drush sapi-rt`. `sapi-r` keeps the current documents searchable meanwhile. `sapi-c` empties the index first, so the
search shows nothing until the active signs have been indexed again.

### Custom paragraphs

#### List of Plans (list_of_plans)
This paragraph lists the city development plans for people to see and comment.

- **Module:** helfi_kymp_plans
- **API:** https://ptp.hel.fi/rss/nahtavana_nyt/
- **Cron:** invalidate-tags-kymp

##### How it works
The paragraph has configurable title and description fields, but the rest of the logic is hardcoded. On page load, the
API is queried and the result is cached. The plans are then displayed in the block. A simple JavaScript is used to
toggle the visibility of the plans. The related JavaScript and PHP code can be found [here](https://github.com/City-of-Helsinki/drupal-helfi-kymp/tree/dev/public/modules/custom/helfi_kymp_plans).
The template for the paragraph is located in the [`hdbt_subtheme`](https://github.com/City-of-Helsinki/drupal-helfi-kymp/blob/dev/public/themes/custom/hdbt_subtheme/templates/paragraph/paragraph--list-of-plans.html.twig).
Cron is used to clear the cached plans once an hour.

#### District and Project Search (district_and_project_search)
The District and Project Search tool allows users to search for city districts and development projects.

The District and Project Search is a React search that uses views listing (`district_and_project_search`) as a fallback
when JavaScript is not enabled. All React searches are in the `hdbt` theme, so most of the related logic is also found
there. The district_and_project_search paragraph has an editable title and description. When development on the feature
started the city districts were imported using [`helfi_kymp_migrations`](#helfi-kymp-migrations-helfi_kymp_migrations-module) module.

- **Module:** part of helfi_kymp_content
- **React:** district-and-project-search
- **ElasticSearch:** districts, districts_for_filters, projects, project_phases, project_themes and project_types indexes

##### How it works
Districts and subdistricts have been added to the Drupal database via the [`helfi_kymp_migrations`](#helfi-kymp-migrations-helfi_kymp_migrations-module)
module. Projects are created manually by content creators. Searching for projects works like any other React search.

#### Project Listing (project-listing)
A Project List paragraph displays [Projects](#project-project) based on the referenced [District](#district-district) in
the Area field (`field_project_list_district`). To link the block to the [District and Project Search](#district-and-project-search-district_and_project_search),
add the Search Link Parameters (`field_search_link_parameters`).

##### How it works
The paragraph uses a view called Project List (`project_list`)to filter desired projects based on the given contextual
filter, which is the District in this case. The paragraph also includes editable title and description fields.

#### Journey Planner (journey_planner)
An embedded external tool by HSL allows users to find bike routes within the HSL area.

##### How it works
The paragraph contains title and description fields, and includes an embedded iframe. This iframe is hardcoded into the
`hdbt_subtheme` [here](https://github.com/City-of-Helsinki/drupal-helfi-kymp/blob/dev/public/themes/custom/hdbt_subtheme/hdbt_subtheme.theme)
and is not configurable through the editor. The layout is constructed in the template using data provided by the
`hdbt_subtheme` preprocess hook.

#### Ploughing Schedule (ploughing_schedule)
The Ploughing Schedule paragraph is a tool that allows website users to get an estimated snow ploughing schedule for a
specific street.

This search functionality is built with React and does not have any fallback listing or similar feature. All
React-based searches are located in the `hdbt` theme, where most of the related logic is implemented.

- **Module**: helfi_kymp_content
- **Cron:** street_data
- **Street-data api:** https://kartta.hel.fi/ws/geoserver/avoindata/wfs
- **ElasticSearch:** street_data -index
- **React:** hdbt/ploughing-schedule

##### How it works
Unlike other ElasticSearch implementations, the ploughing schedule does not use the Drupal database as a data source.
Instead, the data is directly fetched from an API and indexed into ElasticSearch. A cron job automatically indexes the
data into the `street_data` index once a day. The UI is a simple React application.

### Helfi Custom Test Content (helfi_custom_test_content module)
This module depends on another test content creation module called `helfi_test_content`. The purpose of this module is
to provide additional custom test content unique to this instance, allowing developers to test components without
manually creating content.

### Helfi kymp migrations (helfi_kymp_migrations module)
Most likely useless module to be disabled and removed. REMOVE THIS FROM DOCUMENTATION IF THE CUSTOM MODULE HAS BEEN
REMOVED.
