# 0006 API and MCP write authorization by resource scope

## Status

Accepted

## Date

2026-12-05

## Context

Excubia had environment switches that globally enabled or disabled AI and MCP writes, beside per-key resource scopes. That made effective access depend on two switches and diverged from the shared resource-scope contract.

## Decision

API and MCP write access follows the key's resource write permission and the creator's role. Remove Excubia's AI and MCP global write switches during the resource-scope rollout. REST and MCP share the same resource and action vocabulary; tools check effective access at discovery and invocation. Human approval, audit and similar gates stay separate where an operation is dangerous.

## Alternatives considered

- Keep global write switches as a fleet kill switch: rejected; they duplicate and contradict per-key scopes.
- Different write rules for the assistant and for MCP: rejected; one vocabulary covers both.

## Consequences

Configuration that only muted writes goes away. Operators grant writes through scopes and roles. Step-up style controls remain explicit product rules where a write is dangerous.

## Links

- Resource-scope contract: [app-ui `docs/api-keys.md`](https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md#permission-vocabulary)
