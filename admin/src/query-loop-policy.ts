export function queryLoopPolicyPath(siteWide: boolean): string[] {
  return [...(siteWide ? ["design_policy"] : []), "block_extensions", "query_loop_materializer"];
}

export function queryLoopPolicy(payload: Record<string, unknown>, siteWide: boolean): Record<string, unknown> {
  let value: unknown = payload;
  for (const key of queryLoopPolicyPath(siteWide)) {
    if (!value || typeof value !== "object" || Array.isArray(value)) return {};
    value = (value as Record<string, unknown>)[key];
  }
  return value && typeof value === "object" && !Array.isArray(value) ? value as Record<string, unknown> : {};
}

export const queryLoopRequiredBlocks = ["core/query", "core/post-template", "core/post-title"];
export const queryLoopPaginationBlocks = [
  "core/query-pagination", "core/query-pagination-previous", "core/query-pagination-numbers", "core/query-pagination-next"
];
