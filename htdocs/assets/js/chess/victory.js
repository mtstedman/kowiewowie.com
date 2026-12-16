const decisiveWinner = (game) => {
    const results = [game?.rules_state?.result, game?.result].map((result) => String(result || ''));
    if (results.includes('1-0')) {
        return 'white';
    }
    if (results.includes('0-1')) {
        return 'black';
    }
    return '';
};

export const detectVictory = (previousGame, nextGame) => {
    if (!previousGame || typeof previousGame !== 'object' || !nextGame || typeof nextGame !== 'object') {
        return null;
    }
    if (String(previousGame.status || '') === 'completed' || String(nextGame.status || '') !== 'completed') {
        return null;
    }

    const winner = decisiveWinner(nextGame);
    if (winner === '') {
        return null;
    }

    const winnerName = winner === 'white' ? 'White' : 'Black';
    return {
        winner,
        label: `Huzzah! ${winnerName} wins!`,
    };
};

export const playFanfare = async () => {
    try {
        const AudioContextClass = globalThis.AudioContext || globalThis.webkitAudioContext;
        if (typeof AudioContextClass !== 'function') {
            return;
        }

        const context = new AudioContextClass();
        if (context.state === 'suspended') {
            await context.resume();
        }
        if (context.state !== 'running') {
            await context.close?.();
            return;
        }

        const masterGain = context.createGain();
        const start = context.currentTime + 0.02;
        const notes = [
            { frequency: 392, offset: 0, duration: 0.22 },
            { frequency: 523.25, offset: 0.24, duration: 0.22 },
            { frequency: 659.25, offset: 0.48, duration: 0.25 },
            { frequency: 783.99, offset: 0.76, duration: 0.55 },
            { frequency: 659.25, offset: 0.76, duration: 0.55 },
        ];

        masterGain.gain.setValueAtTime(0.0001, start);
        masterGain.gain.exponentialRampToValueAtTime(0.18, start + 0.04);
        masterGain.gain.setValueAtTime(0.18, start + 1.15);
        masterGain.gain.exponentialRampToValueAtTime(0.0001, start + 1.38);
        masterGain.connect(context.destination);

        for (const note of notes) {
            const oscillator = context.createOscillator();
            const noteGain = context.createGain();
            const noteStart = start + note.offset;
            const noteEnd = noteStart + note.duration;

            oscillator.type = 'sawtooth';
            oscillator.frequency.setValueAtTime(note.frequency, noteStart);
            noteGain.gain.setValueAtTime(0.0001, noteStart);
            noteGain.gain.exponentialRampToValueAtTime(0.55, noteStart + 0.025);
            noteGain.gain.exponentialRampToValueAtTime(0.0001, noteEnd);
            oscillator.connect(noteGain);
            noteGain.connect(masterGain);
            oscillator.start(noteStart);
            oscillator.stop(noteEnd + 0.02);
        }

        globalThis.setTimeout?.(() => {
            try {
                const closing = context.close?.();
                closing?.catch?.(() => {});
            } catch {
                // Closing an audio context is best-effort cleanup.
            }
        }, 1600);
    } catch {
        // Audio is an enhancement; autoplay policy and device failures are harmless.
    }
};

let overlay = null;
let hideTimer = 0;

const dismissOverlay = () => {
    if (!overlay) {
        return;
    }
    overlay.hidden = true;
    overlay.classList.remove('chess-victory-visible');
    globalThis.clearTimeout?.(hideTimer);
    hideTimer = 0;
};

const handleVictoryKeydown = (event) => {
    if (event.key === 'Escape' && overlay?.hidden === false) {
        dismissOverlay();
    }
};

const ensureOverlay = () => {
    if (overlay || typeof document === 'undefined' || !document.body) {
        return overlay;
    }

    overlay = document.createElement('div');
    overlay.className = 'chess-victory-overlay';
    overlay.hidden = true;
    overlay.setAttribute('role', 'status');
    overlay.setAttribute('aria-live', 'polite');
    overlay.setAttribute('aria-atomic', 'true');

    const banner = document.createElement('div');
    banner.className = 'chess-victory-banner';

    const message = document.createElement('strong');
    message.className = 'chess-victory-message';

    const hint = document.createElement('span');
    hint.className = 'chess-victory-hint';
    hint.textContent = 'Click or press Escape to dismiss';

    banner.append(message, hint);
    overlay.append(banner);
    overlay.addEventListener('click', dismissOverlay);
    document.addEventListener('keydown', handleVictoryKeydown);
    document.body.append(overlay);
    return overlay;
};

export const showVictory = (victory) => {
    const victoryOverlay = ensureOverlay();
    if (!victoryOverlay || !victory?.label) {
        return;
    }

    const message = victoryOverlay.querySelector('.chess-victory-message');
    if (message) {
        message.textContent = victory.label;
    }

    globalThis.clearTimeout?.(hideTimer);
    victoryOverlay.hidden = false;
    victoryOverlay.classList.remove('chess-victory-visible');
    // Force a layout read so a later victory can replay the entrance animation.
    void victoryOverlay.offsetWidth;
    victoryOverlay.classList.add('chess-victory-visible');
    hideTimer = globalThis.setTimeout?.(dismissOverlay, 4200) || 0;
};
