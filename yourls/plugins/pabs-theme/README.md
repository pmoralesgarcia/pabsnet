# Pabs Theme

A simple, responsive theme for the YOURLS admin pages, with light, dark and system modes. Tested with YOURLS 1.10.0 and 1.10.6.

Turn it on under **Plugins**. Turning it off brings back the standard look; it changes no YOURLS files and stores nothing in the database. It loads nothing from other sites and needs no build step.

- **Menu:** a bar at the top, with Links, Tools and Plugins moving to the bottom of the screen on phones.
- **Links:** short link, destination, date and clicks. Stats, Share, Edit, Delete, the exact time and the IP address are in each link's ⋯ menu. On phones each link is a card.
- **Search:** always visible. Sorting, dates and click limits are behind **Filters**.
- **Color mode:** follows the device until you pick one. The choice is remembered in that browser.

Charts on the stats page are drawn by Google (that is part of YOURLS), so they stay on a light panel in dark mode.

## Files

- `plugin.php`: page head, menu and table changes, all through YOURLS hooks
- `assets/theme.css`: colors are the variables at the top
- `assets/theme.js`: color mode, menus, copy buttons and the search box
