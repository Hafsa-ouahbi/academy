import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { MonitorPlay } from 'lucide-react';
import { cn } from '@/lib/utils';

const JITSI_SCRIPT_ID = 'jitsi-external-api';
const JITSI_SCRIPT_URL_KEY = '__ACADEMY_JITSI_SCRIPT_URL__';
const HANGUP_TIMEOUT_MS = 2000;
const JITSI_IFRAME_ALLOW =
    'camera; microphone; display-capture; fullscreen; autoplay; clipboard-write';

// kMeet's default button order lists "recording" twice, which shows the button
// twice. Naming it as a main button avoids that list. Jitsi picks the entry whose
// length matches the available width, so one is needed for every size it uses.
// The other names only fill the length: buttons not in toolbarButtons stay hidden.
const FILLER_TOOLBAR_BUTTONS = [
    'microphone',
    'camera',
    'desktop',
    'chat',
    'raisehand',
    'reactions',
    'participants-pane',
    'tileview',
    'invite',
];
const MAIN_TOOLBAR_BUTTONS = FILLER_TOOLBAR_BUTTONS.map((_, index) => [
    'recording',
    ...FILLER_TOOLBAR_BUTTONS.slice(0, index + 1),
]);

const jitsiScriptPromises = new Map();

function loadJitsiExternalApi(scriptUrl) {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return Promise.reject(new Error('Jitsi can only load in the browser.'));
    }

    const existingScript = document.getElementById(JITSI_SCRIPT_ID);
    const existingScriptMatches = existingScript?.src === scriptUrl;

    if (
        window.JitsiMeetExternalAPI &&
        (window[JITSI_SCRIPT_URL_KEY] === scriptUrl || existingScriptMatches)
    ) {
        window[JITSI_SCRIPT_URL_KEY] = scriptUrl;
        return Promise.resolve(window.JitsiMeetExternalAPI);
    }

    if (
        window.JitsiMeetExternalAPI &&
        window[JITSI_SCRIPT_URL_KEY] !== scriptUrl
    ) {
        return Promise.reject(
            new Error('Jitsi script source changed. Please refresh the page.'),
        );
    }

    if (jitsiScriptPromises.has(scriptUrl)) {
        return jitsiScriptPromises.get(scriptUrl);
    }

    const jitsiScriptPromise = new Promise((resolve, reject) => {
        if (existingScript) {
            if (!existingScriptMatches) {
                reject(new Error('Jitsi script URL changed after loading.'));
                return;
            }

            if (window.JitsiMeetExternalAPI) {
                window[JITSI_SCRIPT_URL_KEY] = scriptUrl;
                resolve(window.JitsiMeetExternalAPI);
                return;
            }

            existingScript.addEventListener('load', () => {
                window[JITSI_SCRIPT_URL_KEY] = scriptUrl;
                resolve(window.JitsiMeetExternalAPI);
            });
            existingScript.addEventListener('error', () =>
                reject(new Error('Jitsi could not be loaded.')),
            );
            return;
        }

        const script = document.createElement('script');

        script.id = JITSI_SCRIPT_ID;
        script.src = scriptUrl;
        script.async = true;
        script.onload = () => {
            window[JITSI_SCRIPT_URL_KEY] = scriptUrl;
            resolve(window.JitsiMeetExternalAPI);
        };
        script.onerror = () => reject(new Error('Jitsi could not be loaded.'));

        document.body.appendChild(script);
    });

    jitsiScriptPromises.set(scriptUrl, jitsiScriptPromise);

    return jitsiScriptPromise;
}

function applyJitsiIframePermissions(api) {
    const iframe = api.getIFrame?.();

    if (!iframe) {
        return;
    }

    iframe.setAttribute('allow', JITSI_IFRAME_ALLOW);
    iframe.allowFullscreen = true;
    iframe.style.width = '100%';
    iframe.style.height = '100%';
    iframe.style.display = 'block';
    iframe.style.border = '0';
}

export default function MainVideoArea({
    session,
    jitsiAccess,
    streamEndedByStaff = false,
    joinedElsewhere = false,
    currentParticipant,
    currentUser,
    isFocusMode = false,
    isJoined = false,
    canJoin = false,
    isJoining = false,
    onJoin,
    showNativeRecordingControl = false,
    onJitsiApiReady,
    onJitsiApiDisposed,
    onJitsiMediaStateChange,
}) {
    const subject =
        jitsiAccess?.subject ?? session?.title ?? 'Classroom session';
    const jitsiDomain = jitsiAccess?.domain;
    const jitsiScriptUrl = jitsiAccess?.script_url;
    const jitsiRoomName = jitsiAccess?.room_name ?? session?.jitsi_room_name;
    const displayName =
        jitsiAccess?.display_name ??
        currentParticipant?.user?.name ??
        currentUser?.name ??
        'Guest';
    const jitsiContainerRef = useRef(null);
    const jitsiApiRef = useRef(null);
    const displayNameRef = useRef(displayName);
    const subjectRef = useRef(subject);
    const currentParticipantRef = useRef(currentParticipant);
    // Read once when the call opens: resizing the window must not restart it.
    const showNativeRecordingControlRef = useRef(showNativeRecordingControl);
    const onJitsiApiReadyRef = useRef(onJitsiApiReady);
    const onJitsiApiDisposedRef = useRef(onJitsiApiDisposed);
    const onJitsiMediaStateChangeRef = useRef(onJitsiMediaStateChange);
    const [jitsiStatus, setJitsiStatus] = useState('idle');
    const [jitsiError, setJitsiError] = useState(null);

    const canStartRoom = Boolean(
        jitsiAccess?.can_start_room || jitsiAccess?.is_host,
    );
    const hostIsOnline = Boolean(
        jitsiAccess?.room_is_live || jitsiAccess?.host_is_online,
    );
    const shouldMountJitsi =
        !streamEndedByStaff && isJoined && (canStartRoom || hostIsOnline);
    const isWaitingForTeacher = isJoined && !canStartRoom && !hostIsOnline;
    const showJoinButton = !isJoined && canJoin;
    const requiresToken = Boolean(jitsiAccess?.auth_enabled);
    const hasValidJitsiConfig = Boolean(
        jitsiDomain &&
            jitsiScriptUrl &&
            jitsiRoomName &&
            (!requiresToken || jitsiAccess?.jwt),
    );

    const disposeJitsi = useCallback(() => {
        const api = jitsiApiRef.current;

        if (!api) {
            return;
        }

        jitsiApiRef.current = null;
        onJitsiApiDisposedRef.current?.();

        // Removing the iframe straight after "hangup" cuts the goodbye message,
        // and the others keep seeing a ghost of this person. Hide it, then
        // remove it once Jitsi confirms (or after a short wait).
        const iframe = api.getIFrame?.();

        if (iframe) {
            iframe.style.display = 'none';

            // When the whole page is going away, move the iframe out of it so
            // the goodbye can still be sent. moveBefore keeps it running, unlike
            // appendChild. Browsers without it drop the call when it times out.
            if (iframe.isConnected && document.body.moveBefore) {
                document.body.moveBefore(iframe, null);
            }
        }

        const removeCall = () => {
            window.clearTimeout(timeoutId);

            try {
                api.dispose();
            } catch {
                // Already removed together with the page.
            }
        };
        const timeoutId = window.setTimeout(removeCall, HANGUP_TIMEOUT_MS);

        api.addListener?.('videoConferenceLeft', () =>
            window.setTimeout(removeCall),
        );

        try {
            api.executeCommand?.('hangup');
        } catch {
            removeCall();
        }
    }, []);

    // A layout effect cleans up before React removes the page from the DOM; a
    // normal effect would run when the iframe is already gone.
    useLayoutEffect(() => disposeJitsi, [disposeJitsi]);

    useEffect(() => {
        displayNameRef.current = displayName;
        subjectRef.current = subject;
        currentParticipantRef.current = currentParticipant;
        showNativeRecordingControlRef.current = showNativeRecordingControl;
        onJitsiApiReadyRef.current = onJitsiApiReady;
        onJitsiApiDisposedRef.current = onJitsiApiDisposed;
        onJitsiMediaStateChangeRef.current = onJitsiMediaStateChange;
    }, [
        currentParticipant,
        displayName,
        onJitsiApiDisposed,
        onJitsiApiReady,
        onJitsiMediaStateChange,
        showNativeRecordingControl,
        subject,
    ]);

    useEffect(() => {
        let cancelled = false;
        const jitsiListeners = [];

        const removeJitsiListeners = () => {
            jitsiListeners.forEach(([api, eventName, handler]) => {
                api.removeListener?.(eventName, handler);
            });
            jitsiListeners.length = 0;
        };

        if (!shouldMountJitsi) {
            disposeJitsi();
            setJitsiStatus('idle');
            setJitsiError(null);
            return undefined;
        }

        if (!hasValidJitsiConfig) {
            disposeJitsi();
            setJitsiStatus('error');
            setJitsiError('Jitsi video is not configured for this session.');
            return undefined;
        }

        if (!jitsiContainerRef.current || jitsiApiRef.current) {
            return undefined;
        }

        setJitsiStatus('loading');
        setJitsiError(null);

        loadJitsiExternalApi(jitsiScriptUrl)
            .then((JitsiMeetExternalAPI) => {
                if (
                    cancelled ||
                    !jitsiContainerRef.current ||
                    jitsiApiRef.current
                ) {
                    return;
                }

                const nativeToolbarButtons =
                    showNativeRecordingControlRef.current ? ['recording'] : [];
                const apiOptions = {
                    roomName: jitsiRoomName,
                    parentNode: jitsiContainerRef.current,
                    width: '100%',
                    height: '100%',
                    userInfo: {
                        displayName: displayNameRef.current,
                    },
                    configOverwrite: {
                        prejoinPageEnabled: false,
                        prejoinConfig: {
                            enabled: false,
                        },
                        disableDeepLinking: true,
                        disableInviteFunctions: true,
                        hideConferenceSubject: true,
                        startWithTileView: true,
                        filmstrip: {
                            disabled: true,
                        },
                        startWithAudioMuted: Boolean(
                            currentParticipantRef.current?.is_muted,
                        ),
                        startWithVideoMuted:
                            currentParticipantRef.current?.is_camera_on ===
                            undefined
                                ? true
                                : !currentParticipantRef.current.is_camera_on,
                        toolbarButtons: nativeToolbarButtons,
                        mainToolbarButtons: MAIN_TOOLBAR_BUTTONS,
                    },
                    interfaceConfigOverwrite: {
                        TOOLBAR_BUTTONS: nativeToolbarButtons,
                    },
                };

                if (jitsiAccess?.jwt) {
                    apiOptions.jwt = jitsiAccess.jwt;
                }

                const api = new JitsiMeetExternalAPI(
                    jitsiDomain,
                    apiOptions,
                );

                jitsiApiRef.current = api;
                applyJitsiIframePermissions(api);
                setJitsiStatus('ready');
                onJitsiApiReadyRef.current?.(api);
                onJitsiMediaStateChangeRef.current?.({
                    isAudioMuted: Boolean(
                        currentParticipantRef.current?.is_muted,
                    ),
                    isScreenSharing: Boolean(
                        currentParticipantRef.current?.is_screen_sharing,
                    ),
                    isVideoMuted:
                        currentParticipantRef.current?.is_camera_on ===
                        undefined
                            ? undefined
                            : !currentParticipantRef.current.is_camera_on,
                });

                const addJitsiListener = (eventName, handler) => {
                    api.addListener?.(eventName, handler);
                    jitsiListeners.push([api, eventName, handler]);
                };

                addJitsiListener('videoConferenceJoined', () => {
                    api.executeCommand?.('displayName', displayNameRef.current);
                    api.executeCommand?.('subject', subjectRef.current);

                    // The browser may have refused a device, so read the real
                    // state instead of trusting what was requested.
                    Promise.all([api.isAudioMuted?.(), api.isVideoMuted?.()])
                        .then(([isAudioMuted, isVideoMuted]) => {
                            if (jitsiApiRef.current !== api) {
                                return;
                            }

                            onJitsiMediaStateChangeRef.current?.({
                                ...(typeof isAudioMuted === 'boolean' && {
                                    isAudioMuted,
                                }),
                                ...(typeof isVideoMuted === 'boolean' && {
                                    isVideoMuted,
                                }),
                            });
                        })
                        .catch(() => undefined);
                });
                addJitsiListener('videoMuteStatusChanged', ({ muted }) => {
                    onJitsiMediaStateChangeRef.current?.({
                        isVideoMuted: muted,
                    });
                });
                addJitsiListener('audioMuteStatusChanged', ({ muted }) => {
                    onJitsiMediaStateChangeRef.current?.({
                        isAudioMuted: muted,
                    });
                });
                addJitsiListener('screenSharingStatusChanged', (event) => {
                    onJitsiMediaStateChangeRef.current?.({
                        isScreenSharing: Boolean(event?.on),
                    });
                });
            })
            .catch((error) => {
                if (!cancelled) {
                    setJitsiStatus('error');
                    setJitsiError(
                        error?.message ?? 'Jitsi could not be loaded.',
                    );
                }
            });

        return () => {
            cancelled = true;
            removeJitsiListeners();
            disposeJitsi();
        };
    }, [
        disposeJitsi,
        hasValidJitsiConfig,
        jitsiAccess?.jwt,
        jitsiDomain,
        jitsiRoomName,
        jitsiScriptUrl,
        shouldMountJitsi,
    ]);

    useEffect(() => {
        if (!jitsiApiRef.current || jitsiStatus !== 'ready') {
            return;
        }

        jitsiApiRef.current.executeCommand?.('displayName', displayName);
        jitsiApiRef.current.executeCommand?.('subject', subject);
    }, [displayName, jitsiStatus, subject]);

    return (
        <section
            className={cn(
                'flex h-full min-h-[420px] flex-col overflow-hidden bg-neutral-950 text-white shadow-sm',
                isFocusMode
                    ? 'min-h-0 rounded-none border-0'
                    : 'rounded-2xl border',
            )}
        >
            {!isFocusMode && (
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 px-4 py-3">
                    <div className="min-w-0">
                        <h2 className="truncate text-sm font-medium">
                            {subject}
                        </h2>
                        <p className="truncate text-xs text-white/60">
                            {displayName}
                        </p>
                    </div>
                </div>
            )}

            <div
                className={cn(
                    'relative min-h-0 flex-1',
                    isFocusMode ? 'p-0' : 'p-3',
                )}
            >
                <div
                    id="jitsi-container"
                    ref={jitsiContainerRef}
                    className={cn(
                        'absolute overflow-hidden bg-black shadow-2xl',
                        isFocusMode
                            ? 'inset-0 rounded-none border-0'
                            : 'inset-0 rounded-xl border border-white/10',
                    )}
                    aria-label="Jitsi classroom video"
                >
                    {(streamEndedByStaff || jitsiStatus !== 'ready') && (
                        <div className="absolute inset-0 flex items-center justify-center bg-black/80 backdrop-blur-[1px]">
                            <div className="mx-auto max-w-md px-6 text-center">
                                <div className="mx-auto mb-4 flex size-16 items-center justify-center rounded-full bg-white/10 [@media(max-width:639px)_and_(orientation:portrait)]:hidden">
                                    <MonitorPlay className="size-8 text-white/70" />
                                </div>
                                <p className="text-base font-semibold text-white">
                                    {joinedElsewhere
                                        ? 'You joined from another page'
                                        : streamEndedByStaff
                                        ? 'The coach has left the stream'
                                        : showJoinButton
                                        ? 'Ready to join'
                                        : isWaitingForTeacher
                                          ? 'Waiting For The Coach'
                                        : jitsiStatus === 'error'
                                          ? 'Jitsi video is unavailable'
                                          : 'Loading Jitsi video'}
                                </p>
                                <p className="mt-2 text-sm leading-6 text-white/60">
                                    {joinedElsewhere
                                        ? 'You opened this class in another tab or device, so this page left the call. Join here to move back.'
                                        : streamEndedByStaff
                                        ? 'This classroom stream has ended because the coach or admin left the room.'
                                        : showJoinButton
                                        ? 'Join the session to start the classroom stream.'
                                        : isWaitingForTeacher
                                          ? 'Waiting For The Coach to start the video room...'
                                        : (jitsiError ??
                                          'The meeting is opening inside this classroom area.')}
                                </p>
                                {showJoinButton && (
                                    <button
                                        type="button"
                                        onClick={onJoin}
                                        disabled={isJoining}
                                        className="m-10 rounded-full bg-amber-400 px-5 py-2.5 text-sm font-semibold text-amber-950 shadow-lg shadow-amber-950/20 transition hover:bg-amber-500 disabled:cursor-not-allowed disabled:opacity-60 [@media(max-width:639px)_and_(orientation:portrait)]:m-7"
                                    >
                                        {isJoining
                                            ? 'Joining...'
                                            : 'Join session'}
                                    </button>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}
