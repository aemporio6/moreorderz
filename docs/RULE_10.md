# RULE 10 – nothing is ever lost (owner 20-12-2026 05:41)

Every piece of work is saved, always and everywhere it is safe. If the limit ends, the connection breaks or the container goes, work resumes exactly where it stopped – not one point missed, no excuse. When the owner says "Rule 10" in any project or chat, this is followed. The other work never stops for it.

## Every time
1. Before a long step (tests, deploy, build): push the work in progress – `W=$(git stash create "wip …") && git push -f origin $W:refs/heads/wip`.
2. After every finished step: commit + push `main` and `wip`; one line on top of `docs/RESUME_CODE.md` (neutral, the repo is public) and the same to the project (`claude/RESUME_CODE.md`); the owner's point `claude/NOW.md`: done, half done (files, what is left), next step, waiting for the owner.
3. What the owner types or decides goes into the project the same hour, never only in the chat.
4. Long work continues by itself: after each step a scheduled task 1 minute later continues the chain.
5. Coming back ("Rule 10", "continue", a new chat or container): read `claude/NOW.md`, `claude/RESUME_CODE.md`, `docs/RULE_10.md`, fetch `wip` – carry on from the exact point; never ask again what was answered.
6. Something could not be saved → say so at once, where the newest copy is, and fix it.
7. No secrets in plain text anywhere; real names / figures only in the private project, never in the public repo.
