@once
    @push('scripts')
        <script>
            // Edit and delete buttons in a game's sessions table (game page and the library's inline panel).
            document.addEventListener('alpine:init', () => {
                Alpine.data('sessionEditor', (urlTemplate, asPanel, libraryUrl) => ({
                    session: {}, start: '', end: '', deleting: false, busy: false, error: '',
                    open(row, deleting) {
                        this.session = { ...row.dataset };
                        this.start = this.session.start;
                        this.end = this.session.end;
                        this.deleting = deleting;
                        this.error = '';
                        this.$refs.dialog.showModal();
                    },
                    // Playtime these times will be saved as. Nothing changed: the tracked one.
                    playtime() {
                        if (this.start === this.session.start && this.end === this.session.end) return this.session.duration;
                        const hours = (Date.parse(this.end + 'Z') - Date.parse(this.start + 'Z')) / 3_600_000;
                        return hours > 0 ? fmtDur(hours) : '-';
                    },
                    async submit() {
                        if (this.busy) return;
                        this.busy = true;
                        this.error = '';
                        try {
                            const res = await fetch(urlTemplate.replace('__id__', this.session.id), {
                                method: this.deleting ? 'DELETE' : 'PUT',
                                headers: {
                                    Accept: 'application/json', 'Content-Type': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                                },
                                credentials: 'same-origin',
                                body: this.deleting ? null : JSON.stringify({ started_at: this.start, ended_at: this.end }),
                            });
                            const data = await res.json().catch(() => ({}));
                            if (res.ok) {
                                this.$refs.dialog.close();
                                this.showResult(data);
                            } else if (res.status === 422) {
                                this.error = Object.values(data.errors)[0][0];
                            } else if (res.status === 401 || res.status === 419) {
                                this.error = 'You have been logged out. Reload the page and log in again.';
                            } else if (res.status === 404) {
                                this.error = 'This session no longer exists. Reload the page.';
                            } else {
                                this.error = 'Something went wrong. Try again.';
                            }
                        } catch (e) {
                            this.error = 'Could not reach the server. Try again.';
                        }
                        this.busy = false;
                    },
                    // Every number on the page can change, so load it again.
                    showResult(data) {
                        if (data.game_has_sessions === false) location.href = libraryUrl;
                        else if (asPanel) this.$dispatch('sessions-changed');
                        else location.reload();
                    },
                }));
            });
        </script>
    @endpush
@endonce
