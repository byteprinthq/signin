# Sign-in

People sign in to your panel with an account they already have: Zrzur, Google, Microsoft, GitHub, GitLab, Twitch, Steam, or a provider
of your own. Or with a passkey: a finger, a face or a PIN instead of a password.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The page Sign-in with five providers and the switch for passkeys](art/page.webp)

## What you get

- One button per provider on the sign-in page, under the form or above it. One of them can be the main way: its button then stands first, and the
  form for a password is one press away. The form is never switched off, for anybody.
- A part on the account page, "Ways to sign in": link, unlink, when each was last used. Nobody can take away their last way in.
- A page for the owner: add a provider in four steps, with the redirect address to copy, three short instructions and a link to where the keys are
  made. For the known providers the two keys are all it needs; Steam needs none at all. "Check" asks the provider before anything is saved and says what exactly is wrong, and "Try it with my own account" walks the whole way once without storing anything.
- Passkeys, when you switch them on: people make them on the account page and sign in with one press. You see who has some and can take them away.
- Several providers of the same kind, for example two Keycloaks.
- Rules for each provider: who may use it, who gets a new account, and what that account is called.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in its menu ("Sign-in") from the package, so
that one word stays English.

## Every feature in pictures

### Add a provider

Nine kinds, Zrzur first.

![The first step of adding a provider with the nine kinds](art/kinds.webp)

### Copy the redirect address and enter the keys

Short instructions stand above the boxes.

![The keys step for Zrzur with the redirect address](art/keys.webp)

### Use your own provider

OpenID Connect asks for its address and can carry your own picture.

![The keys step for OpenID Connect with the issuer address](art/keys-oidc.webp)

### Microsoft: say which accounts may come

Everybody, work and school accounts, personal accounts, or one organisation only.

![The keys step for Microsoft with the choice of accounts](art/keys-microsoft.webp)

### GitLab: gitlab.com or your own

Switch on your own GitLab and enter its address.

![The keys step for GitLab with the address of an own GitLab](art/keys-gitlab.webp)

### Steam: nothing to enter

Steam gives out no keys for this.

![The keys step for Steam without any boxes](art/keys-steam.webp)

### Change a provider later

The client secret is never shown again.

![The keys of a saved provider with an empty secret box](art/keys-saved.webp)

### Say who may use it

![The step People with the switch for new accounts and the list of Zrzur servers](art/rules.webp)

### See who is linked

Unlink somebody, or allow somebody who unlinked to come back.

![The people linked with Zrzur and one who unlinked](art/people.webp)

### Delete a provider

![The card that asks before deleting a provider](art/delete.webp)

### Sign in with one press

A provider that is the main way stands first, and the password form is one press away.

![The sign-in page with five buttons](art/login.webp)

### Use the password all the same

![The sign-in page with the password form opened below the buttons](art/password.webp)

### Link your own accounts

The account page shows each way in and when it was last used.

![The account page with the part Ways to sign in](art/account.webp)

### Add a passkey

People give it a name and prove once who they are. Then their device asks for the finger, the face or the PIN.

![The card for adding a passkey with its name and the password](art/passkey-add.webp)

### Sign in with a passkey

One button beside the others. The device shows the passkeys it has for this panel, so nobody types a name.

![The sign-in page with the passkey button](art/passkey-login.webp)

### See who has passkeys

The switch for all of them is on the owner page. Here you can take single ones away.

![The list of people with a passkey and when each was last used](art/passkey-people.webp)

### Unlink with your password

![The card that asks for the password before unlinking](art/confirm.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Sign-in in Arabic, laid out right to left"> <img src="art/phone.webp" width="26%" alt="The sign-in buttons on a phone">

## Install

    byp install https://github.com/byteprinthq/signin

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions.

Your panel needs an https address, and `APP_URL` has to be exactly the address people open, with the same `www` or none, the same port, and nothing
behind it: the panel answers only at the top of an address, not in a folder. The redirect address is made from it. When the owner has the panel open at another
address than `APP_URL` says, the page shows what to change instead of a redirect address that would fail. At another host name of the same panel the buttons say
where to go instead. New people without a confirmed address get a code by e-mail, so for them the panel has to be able to send mail, and its queue worker has to run.

## Settings

Admin, Sign-in. The four steps are: provider, keys, people, check.

What "Check" can know without anybody signing in: whether the provider is there, whether it knows the client ID and the secret, and, at Google and at OpenID
Connect providers that follow the standard, whether it knows the redirect address. Some, such as Zrzur and GitHub, tell the last one only to somebody who is signed in;
"Try it with my own account" in the last step finds it out.

OpenID Connect and OAuth 2 show a plain key. You can choose a picture of your own instead; your browser makes a small PNG of it, and only that is stored.

| Provider | What you need | Gives an e-mail address |
|---|---|---|
| Zrzur | client ID; secret if you have one | no |
| Google | client ID and secret | yes |
| Microsoft | client ID and secret of an app registration | yes, but it proves nothing, see below |
| GitHub | client ID and secret of an OAuth app | yes |
| GitLab | client ID and secret of an application; for your own GitLab its address | yes |
| Twitch | client ID and secret of an application | when a rule needs it |
| Steam | nothing | no |
| OpenID Connect | issuer address, client ID, secret if there is one | when the provider sends it |
| OAuth 2 | three addresses, the names of the fields in the profile, client ID, secret if there is one | when you name the fields |

### Microsoft

Make the app registration in the [Entra admin center](https://entra.microsoft.com) and choose the same accounts there as here. A person is known by their
organisation and their number in it together, as Microsoft asks for it.

The address Microsoft names is whatever an administrator of any organisation entered. Somebody could enter yours. So it never links an
account and never counts for the list of domains: it only stands ready in the box where a new person confirms an address with a code. The rule about
recognising people by their address is not offered here. The same holds when somebody enters Microsoft as an OpenID Connect provider.

### Steam

Steam speaks OpenID 2.0 and says one thing: the number of the account. No name, no address. The panel asks Steam itself whether the answer is real,
and takes each one once. A new person therefore enters an address and confirms it with a code, and gets a neutral user name. No address is ever made up.

### A GitLab of your own

Its address goes through the same guard as every other: only public https, no private networks, and nothing is followed to another place. For a GitLab in your own network see
"A provider inside your own network".

### Others

OpenID Connect is for Authentik, Keycloak and others that describe themselves at `/.well-known/openid-configuration`. The provider has to sign with a key
(RS, PS, ES or EdDSA). HS256, which signs with the client secret, is refused; at Authentik choose a signing key for that reason.

For something that only speaks OAuth 2, such as Paymenter, take the addresses from its documentation of your version.

| Rule | At first | What it does |
|---|---|---|
| Recognise people by their e-mail address | off | When the provider says an address is verified and an account here has the same one, the person can link both. See below what they have to prove. Never for administrators or people with a Staff role |
| Make an account for new people | off | Off: only people with an account here can use the button, after linking it |
| Only members of these Zrzur servers | empty | Asks Zrzur for the person's servers (`servers.read`) |
| Only e-mail addresses at | empty | Domains, exactly as written; `example.com` does not include `mail.example.com` |
| Look at these lists at every sign-in | on | Whoever no longer fits is refused, as far as the provider tells us their address or servers. Off: only new accounts and new links are looked at |
| User name of a new account | the name at the provider | Or the part of the address before the @, or a neutral one. Names such as `root`, `admin` or `support` become a neutral one, in all seven languages |

New accounts are never administrators. When the provider gives no confirmed address, as Zrzur, the person enters one and confirms it with a code of
six digits (15 minutes, five tries).

### Passkeys

Off at first. Admin, Sign-in switches them on. They work at one address only, the host name in `APP_URL`, and need https there. Whoever moves the panel to another host name
starts again with new ones: that is how passkeys are made, and it is what protects them from copied sign-in pages.

- Only the public half is stored. It is worth nothing to a thief.
- The device has to recognise the person each time. Without a finger, a face or a PIN the answer is refused.
- The two-factor step of the panel is still asked of people who use it.
- To add or remove one, people enter their password, unless they came in through a provider or with a passkey within the last 15 minutes. Adding one sends a letter.
- Twenty at most for each person. Nobody can take away their last way in.
- Switched off, nobody comes in with one, but people and you can still remove them.
- Which make of device it is, is not asked.

### When the e-mail address belongs to an account here

The panel lets people change the address of their account without any proof. So an address alone says nothing: somebody could give their own account the
address of another person and wait for that person to sign in. Before the first link, the person therefore enters both a code sent to that address
and the password of the account, and the page says what is about to be linked. After that the address counts as proven, and a further provider needs one
press. When the address of the account changes, it begins from nothing. Whoever cannot give both signs in as always and links on the account page.

Administrators and everybody with a role of the extension Staff link by hand only. Another extension that hands out rights can name its people:

    Event::listen('signin.powerful', fn (User $user) => $this->hasRights($user) ? true : null);

### Together with Sign-up

With the extension [Sign-up](https://github.com/byteprinthq/signup), what you decided there counts here too: closed means closed, its blocked domains are
blocked, and where it asks for an invite or your approval, people begin there and link afterwards. Without it, everybody a provider lets in and who fits
your lists gets an account at once. The owner page says beside the switch which of these is true for your panel.

### Together with Zrzur Bot

Whoever connects Zrzur here, on the account page or by signing in with it, is known to [Zrzur Bot](https://github.com/byteprinthq/zrzurbot) at once, by the number of their Zrzur account, never by a
name or an e-mail address. The account page says so before connecting, and says what stops before unlinking. Links from before this version are known when the person writes to the bot; the
bot can write first after their next sign-in with Zrzur. A connection made in the bot does not open the account here: signing in needs the link on the account page, with the password.

    \Signin\Zrzur::of($user);        // ['id' => ..., 'name' => ...] or null
    \Signin\Zrzur::user($zrzurId);   // User or null

## Rights

The owner page is for administrators. Everybody else sees their own links only. To link or unlink, people enter their password, unless they came in
through a provider within the last 15 minutes. Everything is written into the activity log: sign-ins, refused sign-ins, links, new accounts, passkeys, changes to providers.

## How it is protected

- The answer of a provider counts once, for ten minutes, and only in the browser that asked. PKCE (S256) is always used, and every provider has its own redirect address.
- ID tokens are checked in full: signature with the provider's published keys, issuer, audience, time, nonce.
- The two-factor step of the panel is still asked. A link by e-mail is stored only after it.
- The session is renewed at sign-in. After it, people only go to pages of this panel.
- An existing account is never handed to somebody because of an e-mail address alone, see above.
- Somebody who unlinked an account, or whose account you deleted, does not come back by themself. The first links again on the account page; the second waits until you allow it, under Admin, Sign-in, People.
- After a new password, the account page offers to unlink everything.
- When an address of a provider changes, its secret has to be entered again.
- Every limit counts before it looks, so many tries at the same moment do not slip through.
- Client secrets are stored encrypted and never shown again. Tokens are not stored; the one from Zrzur is given back at once.
- Of a linked account the panel keeps its name and a hash of its number. For Zrzur it also keeps the number itself, encrypted, so that Zrzur Bot can write to the
  person; it goes with the link and with the account. Steam says no name, so there the public number of the account stands in its place, readable for the owner and in the log.
- When an account is linked, its owner gets a letter.
- Passkeys: each question counts once, for five minutes, in the browser that got it. Address, signature and the counter of the device are checked, and refusals are in the log.

## A provider inside your own network

Addresses in private networks are refused, because whoever can fill in a form should not be able to reach your network through the panel. For a provider
of your own you can allow single addresses in the environment of the panel, not in a form:

    SIGNIN_PRIVATE_ORIGINS=https://auth.home.example,http://keycloak:8080

Exactly these, with scheme and port. For them http is accepted as well, and then anybody in between can read along. Without this line only public https addresses work. Names are taken as they stand: one with letters outside ASCII has to be written in its `xn--` form.

## What leaves your panel

The panel talks to the providers you set up, and to nobody else: it exchanges the code, asks who the person is and, for OpenID Connect, reads the
description and the keys. A check also opens the sign-in page of the provider once, as nobody. The browser goes to the provider only after somebody presses its button. The logos are part of the
package, so no browser loads anything from the providers. Passkeys stay between the browser and your panel. With nothing set up the panel talks to nobody. Where they are from and what their owners ask for stands in [NOTICE](NOTICE).

## Limits

- Switching a provider off at the provider does not end sessions here. Unlinking or removing somebody there does not delete the account here.
- Sessions that are open go on. A person who no longer fits your lists is refused at the next sign-in, not thrown out. Their password keeps working too.
- The panel cannot lock accounts, so this extension cannot either. A deleted account is gone together with its links.
- The address of a provider cannot change while people are linked with it: under another address the same number may be somebody else.
- Tried with a pretended provider (see below) and, for signing in, linking and unlinking, with a Zrzur 27.0.0 on a computer of ours. **Google, Microsoft, GitHub, GitLab,
  Twitch, Steam, Authentik, Keycloak and Paymenter have not been tried with a real account yet;** the pretended ones answer as their documentation says.
- A passkey belongs to the name of the panel. When the panel moves to another address, the old ones are named as such on the account page, open nothing, and
  everybody adds new ones.
- Passkeys were tried with the pretended device of Chrome, not yet with a real phone or security key.
- Steam gives only a number here. Its names would need a key of Valve's Web API, which this extension does not ask for.

## Remove it

    byp remove signin

Providers, links, passkeys and the tables of this extension go with it. Accounts that were made here stay, as do entries in the activity log. People without
a password can get one with "Forgot password".

This is only true while the extension is on. An extension that is switched off is not asked when it is removed, so its tables stay; `byp remove` names them.
When Sign-in is installed again and finds such tables, everything in them starts switched off, and the owner page asks whether to keep or delete it.

## Build it yourself

    byp dev

`tests/` holds the pretended provider, a panel to look at, and what is asked of both. You need Docker, Node and byp:

    tests/look.sh signin-look          a panel with people and a provider, on free ports; prints what to try
    tests/look.sh signin-look test     tests/flow.mjs, every way in and every way that must stay shut; empties people and providers
    tests/look.sh signin-look unit     tests/unit.php, what calculates and reads
    tests/look.sh signin-look clean    takes all of it away

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
