{{--
    WaiterCallAlerts (render hook on every /app page). Inactive: an empty
    element without polling. Active: polls every 5 s (keep-alive, so a
    background tab keeps announcing calls), plays a short tone through
    WebAudio (unlocked by the first click on the page, as browsers require)
    and shows a browser notification while the tab is hidden and permission
    was given ("Tarayıcı bildirimlerini aç" on the waiter calls page).
--}}
<div @if ($active) wire:poll.5s.keep-alive="check" @endif aria-hidden="true">
    @if ($active)
        @script
        <script>
            let audio = null;

            const unlock = () => {
                try {
                    audio ??= new (window.AudioContext || window.webkitAudioContext)();
                    audio.resume();
                } catch {
                    audio = null;
                }
            };

            document.addEventListener('pointerdown', unlock, { once: true });
            document.addEventListener('keydown', unlock, { once: true });

            const tone = () => {
                if (!audio || audio.state !== 'running') {
                    return;
                }

                [0, 0.22].forEach((offset) => {
                    const oscillator = audio.createOscillator();
                    const gain = audio.createGain();
                    const start = audio.currentTime + offset;

                    oscillator.frequency.value = 880;
                    gain.gain.setValueAtTime(0.0001, start);
                    gain.gain.exponentialRampToValueAtTime(0.25, start + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.18);
                    oscillator.connect(gain).connect(audio.destination);
                    oscillator.start(start);
                    oscillator.stop(start + 0.2);
                });
            };

            $wire.on('menitra-waiter-call', ({ title, body }) => {
                tone();

                if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
                    const notification = new Notification(title, { body, tag: `menitra-call-${Date.now()}` });
                    notification.onclick = () => {
                        window.focus();
                        notification.close();
                    };
                }
            });
        </script>
        @endscript
    @endif
</div>
