# Roadmap

**Now: v0.1**, then **v0.2** (v0.1: the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**v0.2** (SPEC §7, "v0.2 scope", F10 to F13, components 17 to 20, and every **v0.2** row of the parity table). v0.2 issues do not wait for a v0.1 release.

**v0.2 build order:** first the open questions SPEC §15, 7 and 8 (which hook, which paths), with a test that shows a watched request's response is unchanged. Then the table upgrade (two columns), `Incoming\KnownPaths`, `Incoming\CallListener`, the retention change (F13), `Rest\IncomingRoutes`, `Admin\IncomingTab`, and the Settings input (F12). The Must never tests (6 and 7) for incoming calls go in the PR of the listener. Uninstall tests are extended last.

**Next:** feedback from the first users, then anything still marked later, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
