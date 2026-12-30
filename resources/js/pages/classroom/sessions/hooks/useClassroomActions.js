import { useCallback, useEffect, useRef, useState } from 'react';

const HEARTBEAT_INTERVAL_MS = 30000;

function readCookie(name) {
    if (typeof document === 'undefined') {
        return null;
    }

    return (
        document.cookie
            .split('; ')
            .find((row) => row.startsWith(`${name}=`))
            ?.split('=')
            .slice(1)
            .join('=') ?? null
    );
}

async function postClassroomRoomAction(classId, action, options = {}) {
    const xsrfToken = readCookie('XSRF-TOKEN');
    const isFormData = options.body instanceof FormData;
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
    };

    if (xsrfToken) {
        headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfToken);
    }

    return fetch(`/classroom/sessions/${classId}/${action}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        ...options,
    });
}

// Several calls can overlap while a page closes, so every page that joins gets
// its own id. crypto.randomUUID is missing on plain http.
function createConnectionId() {
    return (
        window.crypto?.randomUUID?.() ??
        `${Date.now()}-${Math.random().toString(36).slice(2)}`
    );
}

async function getClassroomRoomStatus(classId) {
    return fetch(`/classroom/sessions/${classId}/status`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
}

export default function useClassroomActions({
    canStartRoom = false,
    classId,
    getClassroomData,
    getJitsiSync,
    initialRoomAccess = null,
    initialRoomIsLive = false,
    onLocalLeave,
} = {}) {
    const getClassroomDataRef = useRef(getClassroomData);
    const getJitsiSyncRef = useRef(getJitsiSync);
    const onLocalLeaveRef = useRef(onLocalLeave);
    const connectionIdRef = useRef(null);
    const isJoinedRef = useRef(false);
    const [isJoined, setIsJoined] = useState(false);
    const [isStartingRoom, setIsStartingRoom] = useState(false);
    const [isStoppingRoom, setIsStoppingRoom] = useState(false);
    const [isModeratingParticipant, setIsModeratingParticipant] =
        useState(false);
    const [roomIsLive, setRoomIsLive] = useState(initialRoomIsLive);
    const [roomAccess, setRoomAccess] = useState(initialRoomAccess);
    const [streamEndedByStaff, setStreamEndedByStaff] = useState(false);
    const [joinedElsewhere, setJoinedElsewhere] = useState(false);

    // Every poll carries a fresh token. Keep the one in use while the room is
    // the same, because replacing it would restart the call.
    const applyPolledRoomAccess = useCallback((nextAccess) => {
        setRoomAccess((current) =>
            nextAccess?.room_name && nextAccess.room_name !== current?.room_name
                ? nextAccess
                : current,
        );
    }, []);

    useEffect(() => {
        getClassroomDataRef.current = getClassroomData;
        getJitsiSyncRef.current = getJitsiSync;
        onLocalLeaveRef.current = onLocalLeave;
    }, [getClassroomData, getJitsiSync, onLocalLeave]);

    const classroomData = useCallback(
        () => getClassroomDataRef.current?.() ?? {},
        [],
    );

    const jitsiSync = useCallback(() => getJitsiSyncRef.current?.() ?? {}, []);

    const leaveLocally = useCallback(() => {
        isJoinedRef.current = false;
        setIsJoined(false);
        onLocalLeaveRef.current?.();
    }, []);

    const handleJoin = useCallback(async () => {
        const connectionId = createConnectionId();

        setStreamEndedByStaff(false);
        setJoinedElsewhere(false);
        setIsStartingRoom(true);

        try {
            const response = await postClassroomRoomAction(
                classId,
                canStartRoom ? 'start' : 'participants/join',
                { body: JSON.stringify({ connection_id: connectionId }) },
            );

            if (!response.ok) {
                return;
            }

            const payload = await response.json();
            connectionIdRef.current = connectionId;
            isJoinedRef.current = true;
            setRoomAccess(payload.room_access ?? null);
            setRoomIsLive(Boolean(payload.room_is_live));
            classroomData().applyParticipantResponse?.(payload);
            setIsJoined(true);
        } finally {
            setIsStartingRoom(false);
        }
    }, [canStartRoom, classId, classroomData]);

    const handleLeave = useCallback(async () => {
        if (canStartRoom && roomIsLive) {
            setIsStoppingRoom(true);

            try {
                const response = await postClassroomRoomAction(
                    classId,
                    'stop',
                );

                if (response.ok) {
                    const payload = await response.json();
                    setRoomIsLive(Boolean(payload.room_is_live));
                    classroomData().applyParticipantResponse?.(payload);
                }
            } finally {
                setIsStoppingRoom(false);
            }
        } else {
            const response = await postClassroomRoomAction(
                classId,
                'participants/leave',
                {
                    body: JSON.stringify({
                        connection_id: connectionIdRef.current,
                    }),
                },
            );

            if (response.ok) {
                classroomData().applyParticipantResponse?.(
                    await response.json(),
                );
            }
        }

        leaveLocally();
    }, [canStartRoom, classId, classroomData, leaveLocally, roomIsLive]);

    // Leaving can be closing the tab, or following a link inside the app, which
    // swaps the page without unloading it.
    useEffect(() => {
        const sendLeave = () => {
            if (!isJoinedRef.current) {
                return;
            }

            isJoinedRef.current = false;
            jitsiSync().hangupJitsi?.();
            postClassroomRoomAction(classId, 'participants/leave', {
                keepalive: true,
                body: JSON.stringify({
                    connection_id: connectionIdRef.current,
                }),
            }).catch(() => undefined);
        };

        window.addEventListener('pagehide', sendLeave);
        window.addEventListener('beforeunload', sendLeave);

        return () => {
            window.removeEventListener('pagehide', sendLeave);
            window.removeEventListener('beforeunload', sendLeave);
            sendLeave();
        };
    }, [classId, jitsiSync]);

    useEffect(() => {
        if (!isJoined || !classId) {
            return undefined;
        }

        let cancelled = false;

        const sendHeartbeat = async () => {
            const currentParticipant = classroomData().currentParticipant;

            if (!currentParticipant?.id) {
                return;
            }

            try {
                const response = await postClassroomRoomAction(
                    classId,
                    'heartbeat',
                );

                if (!response.ok || cancelled) {
                    return;
                }

                classroomData().applyParticipantResponse?.(
                    await response.json(),
                );
            } catch {
                // Heartbeat is intentionally best-effort; stale cleanup is authoritative.
            }
        };

        sendHeartbeat();
        const intervalId = window.setInterval(
            sendHeartbeat,
            HEARTBEAT_INTERVAL_MS,
        );

        return () => {
            cancelled = true;
            window.clearInterval(intervalId);
        };
    }, [classId, classroomData, isJoined]);

    useEffect(() => {
        if (!isJoined) {
            return undefined;
        }

        let cancelled = false;

        const pollRoomStatus = async () => {
            try {
                const response = await getClassroomRoomStatus(classId);

                if (!response.ok || cancelled) {
                    return;
                }

                const payload = await response.json();
                const nextRoomIsLive = Boolean(payload.room_is_live);
                const nextCurrentParticipant = payload.participant;
                const currentParticipant =
                    classroomData().currentParticipant;

                if (
                    payload.active_connection_id &&
                    payload.active_connection_id !== connectionIdRef.current
                ) {
                    setJoinedElsewhere(true);
                    leaveLocally();

                    return;
                }

                if (!nextRoomIsLive && roomIsLive) {
                    setRoomIsLive(false);
                    setStreamEndedByStaff(true);
                    classroomData().applyParticipantResponse?.(payload);
                    leaveLocally();

                    return;
                }

                if (
                    currentParticipant?.is_screen_sharing &&
                    nextCurrentParticipant &&
                    !nextCurrentParticipant.can_share_screen
                ) {
                    jitsiSync().stopScreenSharingForRevokedPermission?.();
                }

                applyPolledRoomAccess(payload.room_access);
                setRoomIsLive(nextRoomIsLive);
                classroomData().applyParticipantResponse?.(payload);
            } catch {
                // Temporary polling is best-effort until realtime is added.
            }
        };

        const intervalId = window.setInterval(pollRoomStatus, 4000);

        return () => {
            cancelled = true;
            window.clearInterval(intervalId);
        };
    }, [
        applyPolledRoomAccess,
        classId,
        classroomData,
        isJoined,
        jitsiSync,
        leaveLocally,
        roomIsLive,
    ]);

    const handleModerateParticipant = useCallback(
        async (participant, action) => {
            if (action !== 'screenShare' || !canStartRoom || !participant?.id) {
                return;
            }

            setIsModeratingParticipant(true);

            try {
                const response = await postClassroomRoomAction(
                    classId,
                    `participants/${participant.id}/screen-share`,
                    {
                        body: JSON.stringify({
                            allowed: !participant.can_share_screen,
                        }),
                    },
                );

                if (response.ok) {
                    classroomData().applyParticipantResponse?.(
                        await response.json(),
                    );
                }
            } finally {
                setIsModeratingParticipant(false);
            }
        },
        [canStartRoom, classId, classroomData],
    );

    return {
        handleJoin,
        handleLeave,
        handleModerateParticipant,
        isJoined,
        isModeratingParticipant,
        isStartingRoom,
        isStoppingRoom,
        joinedElsewhere,
        roomAccess,
        roomIsLive,
        streamEndedByStaff,
    };
}
