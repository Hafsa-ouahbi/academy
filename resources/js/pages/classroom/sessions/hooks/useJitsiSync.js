import { useCallback, useRef } from 'react';

function toParticipantMediaPayload(state) {
    const payload = {};

    if (Object.hasOwn(state, 'isAudioMuted')) {
        payload.is_muted = Boolean(state.isAudioMuted);
    }

    if (Object.hasOwn(state, 'isVideoMuted')) {
        payload.is_camera_on = !state.isVideoMuted;
    }

    if (Object.hasOwn(state, 'isScreenSharing')) {
        payload.is_screen_sharing = Boolean(state.isScreenSharing);
    }

    return payload;
}

export default function useJitsiSync({
    canShareScreen = false,
    isJoined = false,
    onParticipantMediaChange,
    onParticipantMediaReset,
} = {}) {
    const jitsiApiRef = useRef(null);
    // What Jitsi last reported, never what a button asked for.
    const jitsiMediaStateRef = useRef({});

    const setJitsiMediaState = useCallback((state) => {
        jitsiMediaStateRef.current = {
            ...jitsiMediaStateRef.current,
            ...state,
        };
    }, []);

    const executeJitsiCommand = useCallback((command) => {
        try {
            jitsiApiRef.current?.executeCommand?.(command);
        } catch {
            // Jitsi commands are local best-effort in Phase 1.
        }
    }, []);

    const onJitsiApiReady = useCallback((api) => {
        jitsiApiRef.current = api;
    }, []);

    const hangupJitsi = useCallback(() => {
        try {
            jitsiApiRef.current?.executeCommand?.('hangup');
        } catch {
            // The page is going away; the conference leave is best-effort.
        }
    }, []);

    const onJitsiApiDisposed = useCallback(() => {
        jitsiApiRef.current = null;
        jitsiMediaStateRef.current = {};
        onParticipantMediaReset?.();
    }, [onParticipantMediaReset]);

    const onJitsiMediaStateChange = useCallback(
        (state) => {
            const payload = toParticipantMediaPayload(state);

            if (!Object.keys(payload).length) {
                return;
            }

            setJitsiMediaState(state);
            onParticipantMediaChange?.(payload);
        },
        [onParticipantMediaChange, setJitsiMediaState],
    );

    const toggleWhenDifferent = useCallback(
        (current, desired, command) => {
            if (typeof current === 'boolean' && current !== desired) {
                executeJitsiCommand(command);
            }
        },
        [executeJitsiCommand],
    );

    // Asks Jitsi for the change. The buttons update when Jitsi confirms it, so a
    // refused microphone or camera never shows as on.
    const requestJitsiMediaChange = useCallback(
        (payload) => {
            if (!isJoined || !jitsiApiRef.current) {
                return;
            }

            const { isAudioMuted, isVideoMuted, isScreenSharing } =
                jitsiMediaStateRef.current;

            if (Object.hasOwn(payload, 'is_muted')) {
                toggleWhenDifferent(
                    isAudioMuted,
                    Boolean(payload.is_muted),
                    'toggleAudio',
                );
            }

            if (Object.hasOwn(payload, 'is_camera_on')) {
                toggleWhenDifferent(
                    isVideoMuted,
                    !payload.is_camera_on,
                    'toggleVideo',
                );
            }

            if (Object.hasOwn(payload, 'is_screen_sharing') && canShareScreen) {
                toggleWhenDifferent(
                    isScreenSharing,
                    Boolean(payload.is_screen_sharing),
                    'toggleShareScreen',
                );
            }
        },
        [canShareScreen, isJoined, toggleWhenDifferent],
    );

    const stopScreenSharingForRevokedPermission = useCallback(() => {
        if (jitsiMediaStateRef.current.isScreenSharing) {
            executeJitsiCommand('toggleShareScreen');
        }

        setJitsiMediaState({
            isScreenSharing: false,
        });
    }, [executeJitsiCommand, setJitsiMediaState]);

    return {
        hangupJitsi,
        onJitsiApiDisposed,
        onJitsiApiReady,
        onJitsiMediaStateChange,
        requestJitsiMediaChange,
        stopScreenSharingForRevokedPermission,
    };
}
