import { Head, router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import Tabs from './partials/Tabs';
import AppLayout from '@/layouts/app-layout';
import LiveStreamBanner from './partials/LiveStreamBanner';

export default function ClasseDetails({ courses = [] , data }) {
       const [selectedStudent, setSelectedStudent] = useState(null);
    const canStartClassroom = data.permissions?.can_start_classroom === true;
    const classIsLive = data.is_live === true;
    const showLiveEntry = canStartClassroom || classIsLive;
    console.log(data);
    return (
        <AppLayout
           breadcrumbs={[
    {
        title: 'Courses Detail',
        href: '/classes',
    },
]}
        >
            <Head title="Classe details" /> 

            {/* //^^ chabab  import your component here tawa7d maycodi hna  khdmo dakchi  fl partials then  importiwh   */}

            {/* live stram banner  */}
  {!selectedStudent && showLiveEntry && (
    <LiveStreamBanner
        classId={data.id}
        actionLabel={classIsLive ? 'Join live session' : 'Start Live Session'}
        description={
            classIsLive
                ? 'This class is live'
                : 'Start and manage your live class session'
        }
        showLiveBadge={classIsLive}
    />
  )}
<Tabs
    classId={data.id}
    students={data.students}
    coach={data.coach}
    recordings={data.recordings}
    canUploadRecordings={data.permissions?.can_upload_recordings === true}
    selectedStudent={selectedStudent}
    setSelectedStudent={setSelectedStudent}
/>
        </AppLayout>
    );
}
