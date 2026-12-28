import { useCallback, useEffect, useMemo, useState } from 'react';

function dedupeParticipants(items) {
    const seen = new Set();

    return items.filter((participant) => {
        const key = participant?.user_id ?? participant?.user?.id ?? participant?.id;

        if (key === undefined || key === null || seen.has(key)) {
            return false;
        }

        seen.add(key);

        return true;
    });
}

function upsertParticipant(items, nextParticipant) {
    if (!nextParticipant?.id) {
        return items;
    }

    if (!items.some((participant) => participant.id === nextParticipant.id)) {
        return [...items, nextParticipant];
    }

    return items.map((participant) =>
        participant.id === nextParticipant.id
            ? {
                  ...participant,
                  ...nextParticipant,
                  user: nextParticipant.user ?? participant.user,
              }
            : participant,
    );
}

export default function useClassroomData({
    jitsiAccess,
    mappedClassroom,
    roomAccess = null,
    roomIsLive = false,
}) {
    const [serverParticipant, setCurrentParticipant] = useState(null);
    // Mic, camera and screen state reported by Jitsi. The server does not know
    // it, so it must win over what the status polling returns.
    const [localMedia, setLocalMedia] = useState(null);
    const currentParticipant = useMemo(
        () =>
            serverParticipant
                ? { ...serverParticipant, ...localMedia }
                : serverParticipant,
        [localMedia, serverParticipant],
    );

    const [serverParticipants, setParticipants] = useState([]);
    const participants = useMemo(
        () =>
            serverParticipants.map((participant) =>
                participant.id === serverParticipant?.id
                    ? { ...participant, ...localMedia }
                    : participant,
            ),
        [localMedia, serverParticipant?.id, serverParticipants],
    );
    const [selectedParticipant, setSelectedParticipant] = useState(null);

    const canStartRoom = Boolean(
        jitsiAccess?.can_start_room || jitsiAccess?.is_host,
    );
    const canShareScreen = Boolean(
        canStartRoom || currentParticipant?.can_share_screen,
    );

    const classroomPermissions = useMemo(
        () => ({
            ...mappedClassroom.permissions,
            can_share_screen: canShareScreen,
            can_moderate_participants: canStartRoom,
            can_start_room: canStartRoom,
        }),
        [canShareScreen, canStartRoom, mappedClassroom.permissions],
    );

    const jitsiAccessForRoom = useMemo(
        () =>
            jitsiAccess
                ? {
                      ...jitsiAccess,
                      ...roomAccess,
                      room_is_live: roomIsLive,
                      host_is_online: roomIsLive,
                      can_share_screen: canShareScreen,
                  }
                : jitsiAccess,
        [canShareScreen, jitsiAccess, roomAccess, roomIsLive],
    );

    // useEffect(() => {
    //     setCurrentParticipant(mappedClassroom.currentParticipant);
    //     setParticipants(mappedClassroom.participants);
    // }, [mappedClassroom.currentParticipant, mappedClassroom.participants]);

    useEffect(() => {
        let isCancelled = false;

        queueMicrotask(() => {
            if (isCancelled) {
return;
}

            setCurrentParticipant(mappedClassroom.currentParticipant ?? null);

            setParticipants(dedupeParticipants(mappedClassroom.participants ?? []));
        });

        return () => {
            isCancelled = true;
        };
    }, [mappedClassroom.currentParticipant, mappedClassroom.participants]);

    const applyLocalMedia = useCallback((payload) => {
        setLocalMedia((current) => ({ ...current, ...payload }));
    }, []);

    const resetLocalMedia = useCallback(() => setLocalMedia(null), []);

    const applyParticipantResponse = useCallback(
        (payload) => {
            if (Array.isArray(payload?.participants)) {
                setParticipants(dedupeParticipants(payload.participants));
            } else if (payload?.participant) {
                setParticipants((items) =>
                    dedupeParticipants(upsertParticipant(items, payload.participant)),
                );
            }

            const nextCurrentParticipant =
                payload?.participant?.is_current_user ||
                payload?.participant?.user_id === currentParticipant?.user_id
                    ? payload.participant
                    : payload?.participants?.find(
                          (participant) => participant.is_current_user,
                      );

            if (nextCurrentParticipant) {
                setCurrentParticipant(nextCurrentParticipant);
            }
        },
        [currentParticipant?.user_id],
    );

    return {
        applyLocalMedia,
        applyParticipantResponse,
        canShareScreen,
        canStartRoom,
        classroomPermissions,
        currentParticipant,
        jitsiAccessForRoom,
        participants,
        resetLocalMedia,
        selectedParticipant,
        setSelectedParticipant,
    };
}
