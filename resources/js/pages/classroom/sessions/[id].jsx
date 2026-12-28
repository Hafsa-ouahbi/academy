import { Head } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import ClassroomHeader from './components/ClassroomHeader';
import ClassroomVideoStage from './components/ClassroomVideoStage';
import {
    DesktopParticipantsSidebar,
    DesktopVideoPanels,
} from './components/DesktopClassroomLayout';
import StackedClassroomLayout from './components/StackedClassroomLayout';
import { buildPendingClassroomState } from './classroomHelpers';
import useBreakpoint from './hooks/useBreakpoint';
import useClassroomActions from './hooks/useClassroomActions';
import useClassroomData from './hooks/useClassroomData';
import useJitsiSync from './hooks/useJitsiSync';

export default function ClassroomSession({
    data = {},
    classroom = {},
    jitsiAccess = null,
}) {
    const mappedClassroom = useMemo(
        () => buildPendingClassroomState(data, classroom),
        [data, classroom],
    );

    const [chatFilterParticipant, setChatFilterParticipant] = useState(null);
    const [activeMobilePanel, setActiveMobilePanel] = useState('participants');
    const [isFocusMode, setIsFocusMode] = useState(false);
    const [activeFocusOverlay, setActiveFocusOverlay] = useState(null);
    const classroomDataRef = useRef(null);
    const jitsiSyncRef = useRef(null);
    const canStartRoomFromAccess = Boolean(
        jitsiAccess?.can_start_room || jitsiAccess?.is_host,
    );
    const initialRoomIsLive = Boolean(
        jitsiAccess?.room_is_live || jitsiAccess?.host_is_online,
    );

    const {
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
    } = useClassroomActions({
        canStartRoom: canStartRoomFromAccess,
        classId: data.id,
        getClassroomData: () => classroomDataRef.current,
        getJitsiSync: () => jitsiSyncRef.current,
        initialRoomAccess: jitsiAccess
            ? {
                  room_name: jitsiAccess.room_name,
                  auth_enabled: jitsiAccess.auth_enabled,
                  jwt: jitsiAccess.jwt,
                  expires_at: jitsiAccess.expires_at,
              }
            : null,
        initialRoomIsLive,
        onLocalLeave: () => {
            setIsFocusMode(false);
            setActiveFocusOverlay(null);
        },
    });

    const {
        applyLocalMedia,
        applyParticipantResponse,
        canShareScreen,
        classroomPermissions,
        currentParticipant,
        jitsiAccessForRoom,
        participants,
        resetLocalMedia,
        selectedParticipant,
        setSelectedParticipant,
    } = useClassroomData({
        jitsiAccess,
        mappedClassroom,
        roomAccess,
        roomIsLive,
    });
    classroomDataRef.current = {
        applyParticipantResponse,
        currentParticipant,
    };

    const { isDesktop, isTablet, isMobile } = useBreakpoint();
    const showNativeRecordingControl = Boolean(
        isJoined && jitsiAccess?.can_record && !isMobile,
    );

    const {
        hangupJitsi,
        onJitsiApiReady,
        onJitsiApiDisposed,
        onJitsiMediaStateChange,
        requestJitsiMediaChange,
        stopScreenSharingForRevokedPermission,
    } = useJitsiSync({
        canShareScreen,
        isJoined,
        onParticipantMediaChange: applyLocalMedia,
        onParticipantMediaReset: resetLocalMedia,
    });
    jitsiSyncRef.current = {
        hangupJitsi,
        stopScreenSharingForRevokedPermission,
    };

    const handleToggleMobilePanel = (panel) => {
        setActiveMobilePanel((value) => (value === panel ? null : panel));
    };

    const revealFocusControls = () => undefined;
    const disabledAction = () => null;

    const videoStage = (
        <ClassroomVideoStage
            isDesktop={isDesktop}
            isFocusMode={isFocusMode}
            session={mappedClassroom.session}
            jitsiAccess={jitsiAccessForRoom}
            streamEndedByStaff={streamEndedByStaff}
            joinedElsewhere={joinedElsewhere}
            currentParticipant={currentParticipant}
            currentUser={mappedClassroom.currentUser}
            participants={participants}
            isJoined={isJoined}
            permissions={classroomPermissions}
            canJoin={mappedClassroom.permissions.can_join}
            isJoining={isStartingRoom}
            onJoin={handleJoin}
            onJitsiApiReady={onJitsiApiReady}
            onJitsiApiDisposed={onJitsiApiDisposed}
            onJitsiMediaStateChange={onJitsiMediaStateChange}
            isParticipantUpdating={false}
            isLeaving={isStoppingRoom}
            areFocusControlsVisible
            isJoinedHostWithNativeRecordingControl={
                showNativeRecordingControl
            }
            onUpdateParticipant={requestJitsiMediaChange}
            onToggleFocusMode={() => setIsFocusMode((value) => !value)}
            revealFocusControls={revealFocusControls}
            onLeave={handleLeave}
            activeFocusOverlay={activeFocusOverlay}
            setActiveFocusOverlay={setActiveFocusOverlay}
            messages={mappedClassroom.messages}
            isSendingMessage={false}
            onSendMessage={disabledAction}
            chatFilterParticipant={chatFilterParticipant}
            setChatFilterParticipant={setChatFilterParticipant}
            onEditMessage={disabledAction}
            onDeleteMessage={disabledAction}
            isModeratingParticipant={isModeratingParticipant}
            onModerateParticipant={handleModerateParticipant}
        />
    );

    return (
        <>
            <Head title={mappedClassroom.session.title} />

            <div className="min-h-screen bg-background text-foreground">
                {!isFocusMode && (
                    <ClassroomHeader
                        session={mappedClassroom.session}
                        currentUser={mappedClassroom.currentUser}
                        currentParticipant={currentParticipant}
                        isJoined={isJoined}
                    />
                )}

                <div
                    className={cn(
                        'flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto',
                        isFocusMode
                            ? 'p-3 md:p-4'
                            : cn(
                                  'p-4 md:p-6',
                                  isMobile && 'pb-24',
                                  isDesktop &&
                                      'grid grid-cols-[minmax(0,1fr)_320px] grid-rows-[minmax(0,1fr)] overflow-hidden',
                              ),
                    )}
                >
                    {/* The video must keep this exact place in every layout:
                        moving it makes React restart the call, which joins the
                        same person again. */}
                    <div
                        className={cn(
                            'flex min-w-0 flex-1 flex-col gap-4',
                            isDesktop && 'h-full min-h-0',
                        )}
                    >
                        {videoStage}

                        {!isFocusMode && isDesktop && (
                            <DesktopVideoPanels
                                resources={mappedClassroom.resources}
                                messages={mappedClassroom.messages}
                                currentUser={mappedClassroom.currentUser}
                                permissions={classroomPermissions}
                                isUploadingResource={false}
                                isDeletingResource={false}
                                onUploadResource={disabledAction}
                                onDeleteResource={disabledAction}
                                isSendingMessage={false}
                                onSendMessage={disabledAction}
                            />
                        )}

                        {!isFocusMode && !isDesktop && (
                            <StackedClassroomLayout
                                isTablet={isTablet}
                                isMobile={isMobile}
                                activeMobilePanel={activeMobilePanel}
                                onToggleMobilePanel={handleToggleMobilePanel}
                                resources={mappedClassroom.resources}
                                messages={mappedClassroom.messages}
                                currentUser={mappedClassroom.currentUser}
                                permissions={classroomPermissions}
                                participants={participants}
                                isUploadingResource={false}
                                isDeletingResource={false}
                                onUploadResource={disabledAction}
                                onDeleteResource={disabledAction}
                                isSendingMessage={false}
                                onSendMessage={disabledAction}
                                isModeratingParticipant={isModeratingParticipant}
                                onModerateParticipant={handleModerateParticipant}
                            />
                        )}
                    </div>

                    {!isFocusMode && isDesktop && (
                        <DesktopParticipantsSidebar
                            currentUser={mappedClassroom.currentUser}
                            permissions={classroomPermissions}
                            participants={participants}
                            selectedParticipant={selectedParticipant}
                            onSelectParticipant={setSelectedParticipant}
                            isModeratingParticipant={isModeratingParticipant}
                            onModerateParticipant={handleModerateParticipant}
                        />
                    )}
                </div>
            </div>
        </>
    );
}
