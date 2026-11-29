#!/usr/bin/env bash
# Stop hook: enforces CLAUDE.md §12 (commit and push after every change).
# - Blocks the stop when the current branch has commits that are not pushed.
# - Warns (does not block) when tracked files have uncommitted changes.
# Untracked files are ignored on purpose (e.g. other people's work in progress).

input="$(cat)"
cd "${CLAUDE_PROJECT_DIR:-.}" 2>/dev/null || exit 0
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || exit 0

# Second stop after a block: never loop forever; just warn.
already_blocked=0
printf '%s' "$input" | grep -Eq '"stop_hook_active"[[:space:]]*:[[:space:]]*true' && already_blocked=1

branch="$(git rev-parse --abbrev-ref HEAD 2>/dev/null)"
upstream="$(git rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null)"

unpushed=0
if [ -n "$upstream" ]; then
  unpushed="$(git rev-list --count "$upstream..HEAD" 2>/dev/null || echo 0)"
elif [ "$branch" != "HEAD" ] && git remote | grep -q .; then
  # Branch has no upstream yet: every local commit not on any remote counts.
  unpushed="$(git rev-list --count HEAD --not --remotes 2>/dev/null || echo 0)"
fi

dirty="$(git status --porcelain --untracked-files=no 2>/dev/null | wc -l | tr -d ' ')"

json_escape() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }

if [ "$unpushed" -gt 0 ] && [ "$already_blocked" -eq 0 ]; then
  reason="CLAUDE.md §12 (mandatory): branch '$branch' has $unpushed commit(s) not pushed to GitHub. Run the checks, then 'git push' now. If the push fails, report the error to the user instead of stopping silently."
  printf '{"decision":"block","reason":"%s"}\n' "$(json_escape "$reason")"
  exit 0
fi

msg=""
[ "$unpushed" -gt 0 ] && msg="$unpushed commit(s) on '$branch' are still not pushed."
[ "$dirty" -gt 0 ] && msg="${msg:+$msg }$dirty tracked file(s) have uncommitted changes. CLAUDE.md §12: commit and push every verified change."
[ -n "$msg" ] && printf '{"systemMessage":"%s"}\n' "$(json_escape "$msg")"
exit 0
