# Plugin Profiler V1

A lightweight WordPress plugin that helps administrators identify potentially heavy plugins by analyzing:

* Registered Hooks
* Plugin Size
* PHP File Count
* Memory Usage
* General Risk Score

## Features

* Admin-only execution
* No impact on normal visitors
* Visual dashboard
* Plugin hook analysis
* Plugin size calculation
* PHP file statistics
* Risk assessment system
* WordPress native interface

## Installation

1. Upload the plugin folder to `/wp-content/plugins/`
2. Activate the plugin
3. Navigate to:

Tools → Plugin Profiler

## Requirements

* WordPress 6.0+
* PHP 8.0+

## Notes

This plugin is intended for diagnostics and performance investigations.

For query-level analysis, enable:

define('SAVEQUERIES', true);

inside `wp-config.php`.

Do not leave SAVEQUERIES enabled on production sites permanently.

## Changelog

### 1.0.0

* Initial release

## License

GPL v2 or later
