---
title: Usage
---

# Usage

Search and filter references by type, record kind and status. Create records as drafts; edit bibliographic details, parent and citation parts. The core model generates the slug and validates hierarchy, ISBN and URL. Use Change status on the view page to publish, archive or return to draft. Replace contributor role accepts the complete set of UUIDs for one approved type, replacing all previous links for that role; an explicitly submitted empty set clears it. A missing ID set is rejected rather than treated as an instruction to delete links. Changing record kind resets the selected parent and clears edition-only fields when leaving edition kind. Open record pages reject changes to the owner context between Livewire requests. Works own authorship; editions and parts inherit it. Cover and gallery uploads use the existing media collections. Deleting a reference cascades through its entire descendant hierarchy (including any owned descendants of a global root). Arbitrary metadata and audit fields are not editable through this adapter.
