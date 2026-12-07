<?php

// Facade Schedule : Laravel 11 ou plus (squelette à reconstituer, voir README « Etat du depot »)
use Illuminate\Support\Facades\Schedule;

// Purge les modèles Prunable : médias jamais rattachés à une publication depuis 24 h (MediaFile::prunable)
Schedule::command('model:prune')->daily();
