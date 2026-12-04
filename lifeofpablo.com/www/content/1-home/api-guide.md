---
Title: API Guide
Published: 2026-04-11 10:38:52
---
# Datenstrom Yellow API Documentation (v1.6.1)

This high-performance JSON API provides programmatic access to your website's content, featuring automated caching, full-text search, and curated content delivery.

## Base URL
The API is accessible at the following base path:
`https://yourdomain.com/api/v1/`

---

## 1. Performance & Caching
To ensure fast response times and low server load, this API includes a built-in caching layer.
* **Cache Lifetime**: 1 hour (3600 seconds).
* **Cache Headers**: 
    * `X-Cache: HIT`: The request was served from a pre-generated static file.
    * `X-Cache: MISS`: The request was processed dynamically and is now cached.
    * `X-Cache: BYPASS`: Real-time result (specifically for `/random` to ensure fresh results).

---

## 2. Discovery Endpoints
Retrieve lists of content across the entire site or specific sections.

* **List All Content**: `/api/v1/all` (or `/api/v1/`)
    * Returns all published pages site-wide.
* **Folder Listing**: `/api/v1/[folder-slug]`
    * Examples: `/api/v1/blog` or `/api/v1/notes`.
    * Handles numerical prefixes automatically (e.g., `1-blog` becomes `/blog`).

---

## 3. Special Content Endpoints
Access curated or randomized content selections.

* **Random Post**: `/api/v1/random`
    * Returns a single random page object. 
    * **Note**: Bypasses cache to ensure a new result on every request.
* **Post of the Day**: `/api/v1/post-of-the-day`
    * Returns a single page object that remains consistent for the current calendar day (resets at midnight).

---

## 4. Filtering and Search
Refine any list view using query parameters. Filters can be combined.

* **Full-Text Search**: `?q=[keyword]`
    * Example: `/api/v1/all?q=yellow`
    * Case-insensitive search across titles and body content.
* **Tag Filtering**: `?tag=[tag-name]`
    * Example: `/api/v1/blog?tag=news`
* **Author Filtering**: `?author=[name]`
    * Example: `/api/v1/all?author=Admin`
* **Pagination Control**:
    * `limit=[number]`: Set items per page (e.g., `?limit=5`).
    * `page=[number]`: Jump to a specific page (e.g., `?page=2`).

---

## 5. Taxonomy & Pretty URLs
Retrieve organization metadata or access content via clean category links.

* **List All Tags**: `/api/v1/tags/`
    * Returns a list of all tags and their respective post counts.
* **Pretty Tag URLs**: `/api/v1/tags/[tag-name]/`
    * Example: `/api/v1/tags/travel/`
    * Shortcut to view all site-wide content with a specific tag.
* **List All Authors**: `/api/v1/authors/`
    * Returns a list of all authors and their post counts.

---

## 6. Individual Item View
Retrieve a single content object with its full content and related suggestions.

* **Specific Page**: `/api/v1/[path-to-page]`
    * Example: `/api/v1/blog/my-post`
* **Related Content**:
    * Individual responses automatically include a `related` array containing the top 3 items sharing the same primary tag.

---

## 7. Response Schema (JSON)

Each result in the `items` array contains:

| Field | Description |
| :--- | :--- |
| `title` | Page title from metadata. |
| `author` | Page author from metadata. |
| `published` | Publication date (YYYY-MM-DD). |
| `tag` | Comma-separated tags. |
| `page_image` | Path to the featured image. |
| `content` | Full HTML rendered content. |
| `url_full` | Absolute canonical URL. |
| `url_path` | Relative site path. |
