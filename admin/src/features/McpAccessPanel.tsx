import { Button, Stack, Text } from "@mantine/core";
import { __ } from "@wordpress/i18n";

export function McpAccessPanel() {
  return <Stack align="flex-start">
    <Text>{__("Manage roles, Cognito groups and OAuth clients in the WP Suite Hub.", "smartcloud-agent-composer")}</Text>
    {window.smartcloudComposerAdmin.mcpSettingsUrl ? <Button component="a" href={window.smartcloudComposerAdmin.mcpSettingsUrl}>{__("Open Admin MCP settings", "smartcloud-agent-composer")}</Button> :
      <Text>{__("You need permission to edit Composer configuration to manage Admin MCP.", "smartcloud-agent-composer")}</Text>}
  </Stack>;
}
