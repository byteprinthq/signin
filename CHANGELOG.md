# Changelog

## 1.0.2

- The picture of a provider comes without a session cookie. Before, a cache in front of the panel, shared by several people, was allowed to keep the picture together with the cookie. This could only matter where such a cache is in use and also keeps cookies; we know of nobody who was affected

## 1.0.1

- Every page of the panel starts faster: the addresses of Sign-in are only read when somebody asks for them

## 1.0.0

- Sign in with Zrzur, Google, GitHub, any OpenID Connect provider and plain OAuth 2
- Link and unlink on the account page
- Rules for each provider: link by e-mail, new accounts, domains, Zrzur servers, user names
- Linking by e-mail only with a code to that address and the password of the account
- Unlinked and deleted people do not come back by themselves, also not with a code that was asked for before
- The lists of domains and servers count for every new link, whatever is chosen for later sign-ins; an address the provider has not confirmed does not count
- Follows the extension Sign-up when it is there
- Owner page with four steps, a check before and after saving, and a walk with your own account
- The logos of the providers, or a picture of your own for others
- A redirect address that is shown only when it will work
- "Connect Zrzur" on the account page, which Zrzur Bot knows as well
- A fault of this extension is written into the log and never stops the panel from deleting somebody
