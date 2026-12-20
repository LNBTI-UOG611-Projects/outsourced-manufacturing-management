import type { HttpExceptionResponse } from '@inertiajs/core';
import { useState, type ChangeEvent } from 'react';

const maxPhotoBytes = 4 * 1024 * 1024;
const sizeMessage = 'Choose a profile photo of 4 MB or smaller.';

export function useProfilePhotoUpload() {
    const [photoError, setPhotoError] = useState('');

    function validatePhoto(event: ChangeEvent<HTMLInputElement>) {
        const file = event.currentTarget.files?.[0];
        if (file && file.size > maxPhotoBytes) {
            event.currentTarget.value = '';
            setPhotoError(sizeMessage);
            return;
        }
        setPhotoError('');
    }

    function handlePhotoHttpException(response: HttpExceptionResponse) {
        if (response.status === 413) {
            setPhotoError(sizeMessage);
            return false;
        }
    }

    return { photoError, validatePhoto, handlePhotoHttpException };
}
