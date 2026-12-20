# Redirect

Redirect sends visitors from old URLs to new ones. Redirects can be added by hand, created automatically when a URL alias changes, and listed on each piece of content's edit form. It also enforces clean, canonical URLs, replacing the Drupal 7 Global Redirect module.

To submit bug reports and feature suggestions, or to track changes, visit the [issue queue](https://www.drupal.org/project/issues/redirect).


## Requirements

This module requires no modules outside of Drupal core.


## Installation

Install as you would normally install a contributed Drupal module. For further information, see [Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).


## Configuration

1. Go to Administration > Configuration > Search and metadata > URL redirects (`/admin/config/search/redirect`).
1. Select "Add redirect", and in the "Path" field enter the old path.
1. In the "To" field, start typing the title of a piece of content to select it. You can also enter an internal path such as `/node/add`, an external URL such as `https://example.com`, or `<front>` for the front page.
1. Select the redirect status, and save. Use 301 Moved Permanently (the default) for pages that have moved for good, and 307 Temporary Redirect for temporary moves. MDN's [redirections guide](https://developer.mozilla.org/en-US/docs/Web/HTTP/Guides/Redirections) explains the other codes.
1. Once a redirect has been added, it's listed in the "URL redirects" section of the content's edit form.

The Settings tab (`/admin/config/search/redirect/settings`) controls:

- automatically creating redirects when URL aliases change;
- keeping the query string through a redirect;
- showing a warning message to redirected users;
- the default redirect status;
- enforcing clean and canonical URLs;
- ignoring redirects on admin paths;
- checking access to the redirected page.

Permissions: "Administer individual URL redirections" lets users add and edit redirects, and "Administer global URL redirection settings" lets them change the settings.


## Included modules

- **Redirect 404** logs requests for pages that don't exist, and lists the most requested ones on the "Fix 404 pages" tab (`/admin/config/search/redirect/404`), so you can add a redirect for each or ignore it. Its settings, on the Redirect settings page, set how many log entries to keep, which pages to ignore, and whether to suppress core's "page not found" log messages. The "Ignore 404 requests" permission lets users ignore requests without changing the settings.
- **Redirect Domain** redirects requests from one domain to another, for whole domains or single paths (`/admin/config/search/redirect/domain`).


## Recommended modules

- [Pathauto](https://www.drupal.org/project/pathauto) generates URL aliases automatically. With Redirect's "Automatically create redirects when URL aliases are changed" setting, links to the old aliases keep working.
- [Pathologic](https://www.drupal.org/project/pathologic) corrects links in content, which helps when a site moves to a new domain or folder.


## Maintainers

- Dave Reid - [Dave Reid](https://www.drupal.org/u/dave-reid)
- Sascha Grossenbacher - [Berdir](https://www.drupal.org/u/berdir)
- Kristen Pol - [Kristen Pol](https://www.drupal.org/u/kristen-pol)
- Oleksandr Dekhteruk - [pifagor](https://www.drupal.org/u/pifagor)
