---
name: sync-main
description: Trigger after a PR is merged, or when the user says "sync main", "clean up branches", "PR merged, pull", "remove merged branches", or runs "/sync-main". Checks every local branch against the remote, deletes only the ones whose work is on origin/main, and fast-forwards local main.
---

# Sync Main: Clean Merged Branches and Pull

PRs here are **squash-merged**, so `git branch --merged` does not list a
merged branch: its commits are not ancestors of `main`. Prove each branch is
merged through its PR instead. Never delete a branch that cannot be proven
merged; report it and leave it.

Follow this workflow:

1. **Pre-flight**: Run `git status --porcelain` and `git stash list`. If the
   working tree has changes, stop and tell the user: switching branches or
   deleting one could lose them. Mention stashes in the final report (they
   are not deleted).
2. **Fetch**: Run `git fetch --prune origin`, then `git branch -vv` to list
   local branches with their upstream state (`gone`, `ahead`, `behind`).
3. **Check each local branch except `main`**. It is merged when **one** holds:
   - `git branch --merged origin/main` lists it (fast-forward or merge commit), or
   - `gh pr list --state merged --head <branch> --json number,headRefOid,mergeCommit`
     returns a PR whose `headRefOid` equals `git rev-parse <branch>`. If the
     local tip differs from `headRefOid`, the branch has commits the PR never
     had: **not merged**.
   As a last check for a squash merge, `git diff --stat <branch> origin/main -- <files the branch changed>`
   (files from `git diff --name-only $(git merge-base <branch> origin/main) <branch>`)
   should be empty; anything shown has since changed on main, which is fine
   only if the PR check above passed.
4. **Report before deleting**: List each branch as merged (with its PR
   number) or not merged (with why: open PR, no PR, local commits not pushed).
5. **Switch and pull**: `git checkout main`, then `git pull --ff-only`. If the
   pull refuses (local main diverged from origin), stop and ask the user; do
   not reset.
6. **Delete merged branches**: `git branch -D <branch>` for each branch proven
   merged in step 3 (`-D` is needed because squash merges are not ancestors).
   Leave every other branch. Do not delete remote branches; GitHub removes
   them on merge.
7. **Finish**: Show `git branch -vv` and `git log --oneline -3`, and summarise
   what was deleted, what was kept and why.

## Rules
- Prefix commands with `rtk` where it helps (`rtk git pull`, `rtk git log`);
  use plain `git` for output you must parse exactly (`rev-parse`, `branch -vv`).
- Never use `git reset --hard`, `git clean` or force pushes in this workflow.
- After pulling, if `composer.lock` or `package-lock.json` changed, tell the
  user to run `composer install` / `npm install`; if
  `resources/telegram-scanner/` changed, mention `npm run build:scanner`.
