const reviewDialog = document.querySelector('#dashboard-review-dialog');
const reviewForm = reviewDialog.querySelector('form');
const comment = reviewForm.elements.namedItem('comment');
const reviewTitle = document.querySelector('#dashboard-review-title');
const reservationLabel = document.querySelector('#dashboard-review-reservation');
const commentLabel = document.querySelector('#dashboard-review-comment-label');
const submitReview = document.querySelector('#dashboard-review-submit');

document.querySelectorAll('[data-reservation-review]').forEach((button) => {
    button.addEventListener('click', () => {
        const decision = button.dataset.reservationReview;
        const rejected = decision === 'Rejected';
        reviewForm.reset();
        reviewForm.elements.namedItem('reservation_id').value = button.dataset.reservationId;
        reviewForm.elements.namedItem('action').value = decision;
        reviewTitle.textContent = rejected ? '退件預約' : '通過預約';
        reservationLabel.textContent = button.dataset.reservationLabel + ' · 預約 #' + button.dataset.reservationId;
        commentLabel.textContent = rejected ? '退件原因（必填）' : '審核意見（選填）';
        comment.required = rejected;
        comment.setCustomValidity('');
        submitReview.textContent = rejected ? '確認退件' : '確認通過';
        reviewDialog.showModal();
        comment.focus();
    });
});

comment.addEventListener('input', () => comment.setCustomValidity(''));
reviewForm.addEventListener('submit', (event) => {
    if (comment.required && comment.value.trim() === '') {
        event.preventDefault();
        comment.setCustomValidity('請填寫退件原因。');
        comment.reportValidity();
    }
});
reviewDialog.querySelector('[data-close-review]').addEventListener('click', () => reviewDialog.close());
