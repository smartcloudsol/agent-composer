---
name: wpsuite-composer
description: Inspect Composer content rules and use the draft, proposal and preview tools authorized for the current connection.
---
# Work within the active Composer configuration

List the tools available to the current connection. In read-only mode, inspect the active configuration and relevant Blueprint, use the field catalog and pattern discovery, and report validation results. If the rendered preview tool is available, use it to show the current accessible revision.

For an editing request, continue only when the corresponding draft or proposal tool appears in the tool list. Validate the proposed content before saving. Re-read the draft or proposal before using a concurrency token. If the required tool is absent, explain which action the current connection can support.

After a successful final write, use the rendered preview tool if authorized and show its result. Use the publication handoff tools when the authorized catalog includes them. Publisher, Site Builder and a custom role with content publication authority can request human approval within the connection's scopes. Approval and publication decisions belong to the human WordPress workflow.

If design context reports omitted sections, call the same tool with the relevant `section`. When the result includes `keys`, request a child with `path` or use `next_offset` to continue listing keys.

When the Site Build configuration tools are available, inspect the current Config Set and clone it before editing, or create a new inactive set. Apply Site Contract and Blueprint changes with the inspected revisions and hashes. Show the diff and validation result, then send the WordPress review link to a human administrator for activation.
