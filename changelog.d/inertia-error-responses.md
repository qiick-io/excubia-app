### Fixed

- **Error pages.** A failed Inertia request no longer opens a modal with a raw error page. Every error status now shows the error page (a 429 outside the data export shows the "back soon" copy and keeps its rate-limit headers). When the page cannot load its usual data, for example while the database is asleep or down, it shows the page without the app shell. A response that is not an Inertia page, such as a proxy error, shows an error toast with a reload action.
