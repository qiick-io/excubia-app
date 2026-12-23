### Fixed

- **Search.** A search or form text with bytes that are not valid UTF-8 no longer answers HTTP 500: the invalid bytes are replaced before the page reads them.
