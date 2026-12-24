#!/usr/bin/env bash
# A panel to look at, with a pretended provider beside it, providers and people. Everything stays on this computer.
#   tests/look.sh <project name>              start it (a few minutes), with one provider
#   tests/look.sh <project name> all|six|away|one other providers: six with long names, or some that do not answer
#   tests/look.sh <project name> code <mail>  the code of the newest letter to this address
#   tests/look.sh <project name> totp         the two-factor code of theo, right now
#   tests/look.sh <project name> language <user> <en|ar|…>
#   tests/look.sh <project name> install      build and install again, after a change
#   tests/look.sh <project name> test [part]  tests/flow.mjs on this panel; it empties providers and people first
#   tests/look.sh <project name> unit         tests/unit.php on this panel
#   tests/look.sh <project name> clean        take all of it away
# Needs docker, node and byp (or BYP=<path of byp>). Free ports and a free address range are found by themselves.
exec node "$(dirname "$0")/look.mjs" "$@"
