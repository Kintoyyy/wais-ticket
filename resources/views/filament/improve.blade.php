<script>
    // "Improve with AI" changes the text where it is. This remembers what they wrote, for Undo.
    document.addEventListener('alpine:init', () => Alpine.store('improved', {
        changes: {},
        // Only while the new wording is still there untouched.
        can(wire, path) {
            const change = this.changes[wire.$id + path]
            return change !== undefined && wire.$get(path) === change.after
        },
        undo(wire, path) { wire.$set(path, this.changes[wire.$id + path].before, false) },
    }))
    window.addEventListener('text-improved', ({ detail: { id, path, before, after } }) => {
        const wire = Livewire.find(id), now = wire?.$get(path) ?? ''
        if (! wire) return
        if (now.trim() !== before) return new FilamentNotification().warning().title('You kept typing, so nothing was changed').send()
        Alpine.store('improved').changes[id + path] = { before: now, after }
        wire.$set(path, after, false)
    })
</script>
