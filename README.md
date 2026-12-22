# FansAPI Profile Sync

Technical assessment submission for FansAPI (Laravel 13, Redis, Laravel Horizon).

See [`fansapi-profile-sync/README.md`](fansapi-profile-sync/README.md) for:
- Setup instructions and local verification steps
- Architecture decisions (dual JSON format, `revision` guard, `ShouldBeUnique`, timeout alignment)
- Verified live Redis queue results (`ext_burst_1` rate-limit isolation vs `ext_good_1` healthy refresh)
- 50M jobs/day scaling analysis
- First-15-minute production incident plan
- Remaining limits and scope notes