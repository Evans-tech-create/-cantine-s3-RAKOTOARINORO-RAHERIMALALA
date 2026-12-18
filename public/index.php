<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;

Flight::set('flight.views.path', __DIR__ . '/../views');

// Page d'accueil : formulaire de réservation et liste des réservations.
Flight::route('GET /', function () {
    $pdo = Database::connexion();

    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => null,        // texte affiché en haut de page
        'type' => 'succes',       // 'succes' ou 'erreur'
        'saisie' => [],           // valeurs à remettre dans le formulaire
        'dateJour' => '2026-03-02',
    ]);
});

// Vos routes sont à ajouter ici, avant Flight::start() (voir ENONCE.md).
Flight::route('POST /reserver', function () {



    // 1. Récupérer les données envoyées par le formulaire.
    $donnees = Flight::request()->data->getData();

    // 2. Récupérer les valeurs.
    $client = trim($donnees['client'] ?? '');
    $menu = trim($donnees['menu'] ?? '');
    $couverts = trim($donnees['couverts'] ?? '');
    $dateDebut = $donnees['date_debut'] ?? '';
    $dateFin = $donnees['date_fin'] ?? '';
    $dateJour = $donnees['date_jour'] ?? '';

    // 3. Initialiser le message d'erreur.
    $erreur = null;

    // 4. Se connecter à la base de données.
    $pdo = Database::connexion();

    
    // R1 : VALIDATION DES INFORMATIONS
    

    // 4.1 Vérifier le nom du client.
    $longueurClient = preg_match_all('/./us', $client);

    if ($longueurClient === false || $longueurClient < 1 || $longueurClient > 40) {
        $erreur = "Le nom du client doit contenir entre 1 et 40 caractères.";
    }

    // 4.2 Vérifier le nombre de couverts.
    if ($erreur === null) {
        $nombreCouverts = filter_var($couverts, FILTER_VALIDATE_INT);

        if ($nombreCouverts === false || $nombreCouverts < 1 || $nombreCouverts > 50) {
            $erreur = "Le nombre de couverts doit être un entier entre 1 et 50.";
        }
    }

    // 4.3 Vérifier que le menu existe.
    if ($erreur === null) {
        $stmtMenu = $pdo->prepare(
            'SELECT COUNT(*) FROM menus WHERE code = :menu'
        );

        $stmtMenu->execute([
            ':menu' => $menu
        ]);

        if ((int) $stmtMenu->fetchColumn() === 0) {
            $erreur = "Le menu sélectionné n'existe pas.";
        }
    }
    
    // R2 : VALIDATION DES DATES


    if ($erreur === null) {

        // Vérifier le format et la validité de la date de début.
        $debut = DateTime::createFromFormat('!Y-m-d', $dateDebut);
        $erreursDebut = DateTime::getLastErrors();

        if (
            $debut === false ||
            ($erreursDebut !== false &&
                ($erreursDebut['warning_count'] > 0 || $erreursDebut['error_count'] > 0)) ||
            $debut->format('Y-m-d') !== $dateDebut
        ) {
            $erreur = "La date de début est invalide. Format attendu : AAAA-MM-JJ.";
        }

        // Vérifier le format et la validité de la date de fin.
        if ($erreur === null) {

            $fin = DateTime::createFromFormat('!Y-m-d', $dateFin);
            $erreursFin = DateTime::getLastErrors();

            if (
                $fin === false ||
                ($erreursFin !== false &&
                    ($erreursFin['warning_count'] > 0 || $erreursFin['error_count'] > 0)) ||
                $fin->format('Y-m-d') !== $dateFin
            ) {
                $erreur = "La date de fin est invalide. Format attendu : AAAA-MM-JJ.";
            }
        }

        // Vérifier que la date de fin n'est pas avant la date de début.
        if ($erreur === null && $fin < $debut) {
            $erreur = "La date de fin doit être supérieure ou égale à la date de début.";
        }

        // Vérifier que la réservation ne dépasse pas 5 jours.
        if ($erreur === null) {

            $duree = $debut->diff($fin)->days + 1;

            if ($duree > 5) {
                $erreur = "La réservation ne peut pas dépasser 5 jours.";
            }
        }
    }


    // R3 : DÉLAI MINIMUM DE RÉSERVATION


    if ($erreur === null) {

        // Transformer la date de référence en objet DateTime.
        $reference = DateTime::createFromFormat('!Y-m-d', $dateJour);

        if ($reference === false) {

            $erreur = "La date de référence est invalide.";

        } else {

            // Calculer la première date autorisée.
            $dateMinimum = clone $reference;
            $dateMinimum->modify('+2 days');

            // Vérifier que la réservation commence suffisamment tard.
            if ($debut < $dateMinimum) {

                $erreur = "La réservation doit commencer au moins 2 jours après la date de référence.";
            }
        }
    }


    // R4 : LIMITE DE 120 COUVERTS PAR JOUR


    if ($erreur === null) {

        // Parcourir chaque jour de la réservation.
        $jour = clone $debut;

        while ($jour <= $fin) {

            $dateVerifiee = $jour->format('Y-m-d');

            // Calculer les couverts déjà réservés pour ce jour.
            $sql = "
                SELECT COALESCE(SUM(couverts), 0)
                FROM reservations
                WHERE statut = 'confirmee'
                AND date_debut <= :date
                AND date_fin >= :date
            ";

            $stmt = $pdo->prepare($sql);

            $stmt->execute([
                ':date' => $dateVerifiee
            ]);

            $couvertsExistants = (int) $stmt->fetchColumn();

            // Vérifier si la nouvelle réservation dépasse la limite.
            if ($couvertsExistants + $nombreCouverts > 120) {

                $erreur = "La capacité maximale de 120 couverts est dépassée le " . $dateVerifiee . ".";

                break;
            }

            // Passer au jour suivant.
            $jour->modify('+1 day');
        }
    }
        
        
        // R5 : CALCUL DU MONTANT DE LA RÉSERVATION
    

        if ($erreur === null) {

            // Récupérer le prix du menu.
            $stmtPrix = $pdo->prepare(
                'SELECT prix FROM menus WHERE code = :menu'
            );
            $stmtPrix->execute([':menu' => $menu]);

            $prixMenu = (int) $stmtPrix->fetchColumn();

            // Calculer le nombre de jours.
            $nombreJours = $debut->diff($fin)->days + 1;

            // Calculer le prix de base.
            $montantBase = $nombreCouverts * $nombreJours * $prixMenu;

            // Calculer le délai de réservation.
            $delai = $reference->diff($debut)->days;

            // Ajouter 10 % si le délai est entre 2 et 4 jours.
            $montant = $montantBase;

            if ($delai >= 2 && $delai <= 4) {
                $montant = intdiv($montantBase * 110, 100);
            }
                            
                // R6 : RÉDUCTION DE 10 %
            
                // Calculer le nombre total de repas.
                $totalRepas = $nombreCouverts * $nombreJours;

                // Appliquer une réduction de 10 % à partir de 100 repas.
                if ($totalRepas >= 100) {
                    $montant = intdiv($montant * 90, 100);
                }

            // Enregistrer la réservation avec son montant.
            $sql = "INSERT INTO reservations
                    (client, menu, couverts, date_debut, date_fin, montant, date_reservation)
                    VALUES
                    (:client, :menu, :couverts, :date_debut, :date_fin, :montant, :date_reservation)";

            $stmt = $pdo->prepare($sql);

            $stmt->execute([
                ':client' => $client,
                ':menu' => $menu,
                ':couverts' => $nombreCouverts,
                ':date_debut' => $dateDebut,
                ':date_fin' => $dateFin,
                ':montant' => $montant,
                ':date_reservation' => $dateJour
            ]);
        }
        // 7. Récupérer la liste actualisée des réservations.
        $reservations = $pdo->query(
            'SELECT * FROM reservations ORDER BY date_debut, id'
        )->fetchAll();

        // 8. Récupérer la liste des menus.
        $menus = $pdo->query(
            'SELECT code, libelle, prix FROM menus ORDER BY prix'
        )->fetchAll();

        // 9. Réafficher la page d'accueil.
        Flight::render('accueil', [
            'reservations' => $reservations,
            'menus' => $menus,
            'message' => $erreur ?? 'Réservation enregistrée avec succès !',
            'type' => $erreur === null ? 'succes' : 'erreur',
            'saisie' => [
                'client' => $client,
                'menu' => $menu,
                'couverts' => $couverts,
                'date_debut' => $dateDebut,
                'date_fin' => $dateFin
            ],
            'dateJour' => $dateJour
        ]);

    });

     

Flight::start();
