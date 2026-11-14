# Batch prompt

Paste the block below into a **fresh** agent session. Change only the batch number. At the end of each session, the agent prints the prompt for the next batch.

```markdown
You are working on the WordPress plugin in this repository. Run **Batch 1** of the codebase-hardening plan.

## Read first
1. `.agents/tasks/codebase-hardening/README.md`: rules, project context, status tables, batch plan.
2. The task files for this batch only (the "Batches" table lists them). Don't read other task files unless one of this batch's tasks points you to one.

## Before starting
- Run `git status` and `git pull --ff-only`. If the tree isn't clean or the pull fails, stop and report.
- Check that the tasks this batch depends on are `done` in the status table. If one isn't, stop and report which.

## For each task in the batch, in order
1. Read every file listed under **Files** before editing. Find code by function or class name, because line numbers may be stale.
2. Implement exactly what the task describes. Out-of-scope findings go in the relevant task file's "Notes from previous sessions", not in code.
3. If the task says to ask the user about a decision, ask, and wait for the answer. Don't guess on those.
4. Meet every acceptance criterion and run the **Verification** steps. If the test harness exists, add tests as the task requires and run `composer test`. Never weaken, skip or delete a test to make it pass.
5. If you can't finish a task, set it to `blocked` with a one-line reason in the status table, append details to that task's notes, and move on only if later tasks in the batch don't depend on it.
6. Set the task's status to `done` in the README, then commit just that task: `git add -A && git commit -m "task NN: <title>"`. Don't use `--no-verify`.

## Finish the batch
1. Update the batch's row in the "Batches" table (`done` or `partial`).
2. Commit the status update if anything is left uncommitted, then `git push`. Never force-push. If the push is rejected, run `git pull --rebase`, resolve, re-run the tests, and push again. If it still fails, stop and report.
3. Reply with:
   - **Summary:** per task, what changed, the test results, and any decisions made or deferred.
   - **Handoff notes:** anything the next session must know that isn't already written in the task files.
   - **Next prompt:** this same prompt in a ```markdown block, with the batch number set to the next batch whose status is `todo` (or `partial`, if it should be retried). If every batch is done, say so instead of giving a prompt.
```
