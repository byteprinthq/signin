# Changelog

## 1.1.0

- Microsoft: everybody, work and school accounts, personal accounts, or one organisation. An e-mail address from there never opens an account
- GitLab, also one of your own
- Twitch
- Steam. It gives a number and nothing else, so new people confirm an e-mail address first
- Passkeys: sign in with a finger, a face or a PIN. Off until you switch them on under Admin, Sign-in
- The owner sees who has passkeys and can remove them
- A passkey belongs to the address of the panel. After a move to another one, the account page says so, and such a passkey no longer counts as a way in
- Fixed: a provider whose address is an IPv6 number could not be asked
- Fixed: the switch that puts the buttons above the password form could not be saved
- Fixed: switching your own Zrzur off again was accepted, but the old addresses stayed
- Stricter with addresses of providers: names that are written in an unusual way are refused, because the panel could have connected to another place than the one it had checked. And it now looks at where it really connected before it sends anything (PHP 8.4) or uses an answer
- The names on the sign-in buttons stand in the middle
- The styles of this extension no longer slow down other pages of the panel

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
