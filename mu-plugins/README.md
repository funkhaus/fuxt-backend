# mu-plugins

Must-use plugins for the WordPress side of our headless sites. The theme does not load them. Upload a file to `wp-content/mu-plugins/` on each site that needs it, and it runs without activation. Delete the file to undo it.

Keep the copy here as the source of truth. When you change a file, bump its `Version:` header, then re-upload it to every site in its table. Re-upload after any host move or backup restore, because those do not always carry `mu-plugins/` over.

## funkhaus-graphql-cookie-auth.php

Lets a site's own frontend use the editor's login for read-only GraphQL queries (the frontend toolbar, draft previews). Every other request that has only the login cookie runs as a guest. The same rule applies on every WPGraphQL version:

- **WPGraphQL 2.5.4 and later** treat a login cookie without a nonce as a guest, which hides the toolbar and breaks draft previews ([PR #3448](https://github.com/wp-graphql/wp-graphql/pull/3448)). This file lets the frontend's read-only queries through.
- **Before 2.5.4**, WPGraphQL checked the nonce after running the query. Any website an editor opened could read drafts and run mutations as them whenever the browser sent the login cookie cross-site. This file closes that gap, so the plugin can be updated later without breaking anything.

Needed on: every Nuxt 2 site whose frontend talks to WordPress through WPGraphQL.

| Site | WPGraphQL (2026-12-14) | Frontend toolbar | File version | Uploaded |
|---|---|---|---|---|
| The Sausage Project | 2.21+ | on | | |
| Initials LA | 2.25.0 | on | | |
| MCJ | 2.25.0 | off | | |
| Smuggler | 2.21+ | off | | |
| Picture North | 1.17.0 | on | | |
| Fela | below 2.7 | on | | |
| MJZ | 2.0.0 | on | | |
| Gersh | below 2.5.4 | off | | |

Tested in WordPress Playground on WPGraphQL 1.17.0, 2.0.0, 2.5.3 and 2.30.0. A read-only query from the frontend origin runs as the editor. The same query from another origin, or with no Origin, runs as a guest. Mutations need a valid nonce, including disguised and batched ones.

### Checking a site after upload

1. Log in to wp-admin on the API host and run this in the DevTools console:

    ```js
    fetch("/graphql", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ query: "{ viewer { name } }" }) }).then((r) => r.json()).then((d) => console.log(d.data.viewer))
    ```

    It should print `null`. The request comes from the API host, not the frontend, so it runs as a guest.

2. Open the frontend while logged in. If the site has the toolbar switched on, it shows. Open a draft's Preview from wp-admin, and the draft renders.
