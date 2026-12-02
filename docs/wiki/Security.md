# Security

## Sign-in

* Passwords, optional TOTP and passkeys per user (**Profile**).
* **Enforce two-step verification:** under Configuration → Security → User settings, either for all users or for administrators only. A user without TOTP or a passkey is sent to the profile page to set it up and cannot go further until it is done. Single sign-on sessions count as verified.
* Resetting or changing a password ends the user's other sessions.
* Failed logins are logged.

## Content-Security-Policy

VM Monitor sends a Content-Security-Policy with a nonce on its inline scripts. The default mode is **report only**: the browser reports what it would have blocked, and the reports appear in Server Logs with source **CSP**. Use the site normally for about a week, open every page you use, and look at the CSP source. If it is empty or only shows things you can explain (for example a browser extension), switch the setting to **On**. If something is reported, fix or report it first. Inline event handlers are still allowed by the policy.

## Reverse proxy and addresses

Set **Trusted proxies** to the addresses of your reverse proxies only. The address that VM Monitor shows in logs, in the API token list and in the audit log comes from there.

## Backups of the application

The backup folder for updates can be chosen. Keep it outside the web root.

## API

Tokens can be limited to IP addresses. See [API](API).

## Reporting a problem

Open a GitHub issue and include the version.
