<?php
/**
 * Shared blocked-word list for Studycord moderation.
 * Whole-word match after normalisation (0→o 1→i 3→e 4→a 5→s @→a $→s !→i),
 * so "n1gger" / "f4ggot" are caught while "class" / "assassin" are not.
 * Add or remove words here — both the auto-ban filter and the admin ban scrub read it.
 */
return [
    // racial / ethnic slurs
    'nigger', 'nigga', 'niggas', 'niggaz', 'kike', 'spic', 'spick', 'chink', 'gook',
    'wetback', 'beaner', 'coon', 'darkie', 'paki', 'raghead', 'towelhead', 'jigaboo',
    // homophobic / transphobic
    'faggot', 'faggots', 'fag', 'fags', 'dyke', 'tranny', 'trannie', 'shemale',
    // ableist
    'retard', 'retarded', 'spaz', 'mongoloid',
    // hate symbols / nazism
    'nazi', 'hitler', 'heil hitler', 'sieg heil', 'kkk', 'white power', 'gas the jews',
];
