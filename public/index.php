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

    // 1Récuperation des données du formulaire
    $donnees = Flight::request()->data->getData();

    // 2Récuperation des valeurs

    $client = trim($donnees['client'] ?? '');
    $menu = $donnees['menu'] ?? '';
    $couverts = $donnees['couverts'] ?? '';
    $dateDebut = $donnees['date_debut'] ?? '';
    $dateFin = $donnees['date_fin'] ?? '';
    $dateJour = $donnees['date_jour'] ?? '';
    
    // 3 Connexion à la base de données
    $pdo = Database::connexion();

    // 4 Requête SQL
    $sql = "INSERT INTO reservations
            (client, menu, couverts, date_debut, date_fin, montant, date_reservation)
            VALUES
            (:client, :menu, :couverts, :date_debut, :date_fin, 0, :date_reservation)";

    // 5 Requete PDO
    $stmt = $pdo->prepare($sql);

    // 6 Execution de la requête avec les valeures recuperées
    $stmt->execute([
        ':client' => $client,
        ':menu' => $menu,
        ':couverts' => (int) $couverts,
        ':date_debut' => $dateDebut,
        ':date_fin' => $dateFin,
        ':date_reservation' => $dateJour
    ]);
    // 7 Récupéreation de  la liste actualisée des réservations
    $reservations = $pdo->query(
        'SELECT * FROM reservations ORDER BY date_debut, id'
    )->fetchAll();

    // 8 Liste des menus
    $menus = $pdo->query(
        'SELECT code, libelle, prix FROM menus ORDER BY prix'
    )->fetchAll();

    // 9 Affichage de la page d'accueil avec le message de succès
    Flight::render('accueil', [
        'reservations' => $reservations,
        'menus' => $menus,
        'message' => 'Réservation enregistrée avec succès !',
        'type' => 'succes',
        'saisie' => [],
        'dateJour' => $dateJour
    ]);

    });

Flight::start();
