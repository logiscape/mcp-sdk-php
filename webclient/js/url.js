// MCP Web Client — checks for URLs that come from the MCP server.

/**
 * True when `value` is an http or https URL (a relative URL resolves against
 * this page). Server-supplied URLs (the OAuth authorization URL, URL-mode
 * elicitation links) must pass this before they are navigated to or linked:
 * a javascript: or data: URL would run script in the web client's origin.
 */
export function isWebUrl(value) {
  try {
    const url = new URL(String(value), window.location.href);
    return url.protocol === 'http:' || url.protocol === 'https:';
  } catch {
    return false;
  }
}
