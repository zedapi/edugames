<?php

return [
    'hub_title' => 'Speed reading',
    'hub_description' => 'A learner reads a passage aloud, the teacher marks the words, and the result is words correct per minute.',
    'create_title' => 'New passage',
    'edit_title' => 'Edit passage',
    'history_title' => 'My readings',
    'create_subtitle' => 'Write the passage yourself or let the AI draft it, then save.',
    'edit_subtitle' => 'You can change the text, the grade label and who sees it.',

    'delete_confirm_title' => 'Delete the passage?',
    'delete_confirm_body' => 'The passage leaves the list. The readings already saved stay.',

    'actions' => [
        'new_passage' => 'New passage',
        'open' => 'Open',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'history' => 'My readings',
        'history_short' => 'My readings',
        'back_to_list' => 'Back to passages',
        'save' => 'Save',
        'cancel' => 'Cancel',
        'generate' => 'Write with AI',
        'search' => 'Search',
    ],

    'fields' => [
        'title' => 'Title',
        'language' => 'Passage language',
        'grade' => 'Grade',
        'body' => 'Passage text',
        'visibility' => 'Visibility',
        'cover_image' => 'Cover image',
        'remove_cover_image' => 'Remove the cover image',
        'topic' => 'Topic',
        'word_count' => 'Approximate number of words',
    ],

    'placeholders' => [
        'title' => 'For example: A walk in the autumn park',
        'body' => 'Write or paste the passage here…',
        'grade' => 'Grade 3',
        'topic' => 'For example: nature, friendship, space',
    ],

    'hints' => [
        'body' => 'Write the text a child reads aloud. Separate paragraphs with an empty line.',
        'grade' => 'A label used for filtering, such as "3rd grade".',
        'cover_image' => 'One picture, shown on the passage card.',
        'visibility' => 'A private passage is seen only by you; a public one is open to everyone.',
    ],

    'visibility' => [
        'private' => 'Private',
        'public' => 'Public',
    ],

    'filters' => [
        'tabs_label' => 'Passage list',
        'mine' => 'My passages',
        'all_languages' => 'Every language',
        'all_grades' => 'Every grade',
        'search_placeholder' => 'Search by title',
        'clear' => 'Clear filters',
    ],

    'board' => [
        'start' => 'Start',
        'finish' => 'Finish',
        'restart' => 'Start again',
        'mark_error' => 'Error',
        'state_correct' => 'correct',
        'state_error' => 'error',
        'mode_hint' => 'Tap the word that was read — only the highlighted word is marked.',
        'marked' => 'Marked',
        'errors' => 'Errors',
        'exit_confirm_title' => 'Leave the reading?',
        'exit_confirm_body' => 'The marks of this reading are not saved.',
        'exit_confirm_action' => 'Leave',
        'prepare_title' => 'Ready to read',
        'prepare_description' => 'Choose the length, then the reading starts after a 3-2-1 count.',
        'duration' => 'Length',
        'duration_option' => ':count min',
        'reader' => 'Who is reading?',
        'reader_placeholder' => 'Pupil\'s name',
        'reader_hint' => 'Optional — the result is saved under this name.',
        'countdown_go' => 'Go',
        'remaining' => 'Time left',
        'state_current' => 'next',
        'font_smaller' => 'Smaller text',
        'font_larger' => 'Larger text',
        'fullscreen_enter' => 'Full screen',
        'fullscreen_exit' => 'Leave full screen',
        'guest_notice' => 'Sign in to keep the result of this reading.',
    ],

    'result' => [
        'reader' => 'Reader',
        'title' => 'Result',
        'wcpm' => 'Words correct per minute',
        'accuracy' => 'Accuracy',
        'words_read' => 'Words read',
        'correct' => 'Correct',
        'errors' => 'Errors',
        'elapsed' => 'Time taken',
        'seconds' => 'seconds',
    ],

    'generate' => [
        'description' => 'Give a topic and a rough length, and the AI drafts the passage.',
        'title' => 'Write a passage with AI',
        'waiting' => 'The passage is being written…',
        'done' => 'The passage is ready. Check it before you save.',
    ],

    'history' => [
        'reader' => 'Reader',
        'empty_title' => 'No reading saved yet',
        'subtitle' => 'The date, speed and accuracy of every reading you saved.',
        'empty' => 'Finish reading a passage aloud and its speed and accuracy are kept here.',
        'date' => 'Date',
        'passage' => 'Passage',
        'wcpm' => 'Words per minute',
        'accuracy' => 'Accuracy',
        'deleted_passage' => 'Deleted passage',
    ],

    'list' => [
        'empty_mine_title' => 'You have no passages yet',
        'empty_mine' => 'Write a new passage and it appears here.',
        'empty_title' => 'No passage yet',
        'empty_filtered_title' => 'No passage matches the filters',
        'empty_filtered' => 'Clear the filters to see the whole list.',
        'empty' => 'Public passages appear here. The ones you write land in this list too.',
        'own_badge' => 'Yours',
        'word_count' => ':count words',
    ],

    'messages' => [
        'started' => 'The reading has started.',
        'saved' => 'The result is saved.',
        'passage_saved' => 'The passage is saved.',
        'passage_deleted' => 'The passage is deleted.',
    ],

    'errors' => [
        'sign_in_to_save' => 'Sign in to save the result of a reading.',
        'no_words_marked' => 'No word was marked, so there is nothing to score.',
        'body_too_short' => 'The passage is too short: write at least ten words.',
        'body_too_long' => 'The passage is too long: at most :max words.',
        'run_too_long' => 'The reading ran too long, so nothing was stored. Start it again.',
        'topic_required' => 'Name the topic of the passage.',
        'save_failed' => 'The result could not be saved. Try again.',
    ],
];
