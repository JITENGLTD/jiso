<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Schema;
use App\Core\Response;
use App\Domain\Business\BusinessService;
use App\Domain\Business\DocumentPdf;
use App\Domain\Chat\ConversationService;
use App\Domain\Media\ImageProcessor;

/**
 * The business module: a shop-front, its catalogue, its records and the
 * documents it produces.
 */
final class BusinessController extends Controller
{

    /**
     * The tables this module needs.
     *
     * An installation that was upgraded by copying the files but without
     * running the installer has none of them. The guard turns the "500,
     * something went wrong" into a sentence that says what to do.
     */
    private const REQUIRED_TABLES = [
        'business_profiles',
        'business_entitlements',
        'business_products',
        'business_portfolio_items',
        'business_customers',
        'business_staff',
        'business_documents',
        'business_document_items',
        'business_projects',
        'business_tasks',
        'business_appointments',
        'business_profile_views',
    ];

    /** @var array<int,array<int,string>> */
    private const REQUIRED_COLUMNS = [

    ];

    /**
     * Stop the request when the database is older than the code.
     */
    private function requireSchema(): void
    {
        Schema::guard(self::REQUIRED_TABLES, self::REQUIRED_COLUMNS);
    }
    /* ------------------------------------------------------------------ */
    /* The profiles of the signed-in account                                */
    /* ------------------------------------------------------------------ */

    /**
     * The profiles the caller owns.
     */
    public function index(Request $request, array $params): array
    {
        $this->requireSchema();
        $userId = $this->userId();

        return [
            'items' => BusinessService::profiles($userId),
            'eligibility' => BusinessService::eligibility($userId),
            'slots' => BusinessService::slots($userId),
        ];
    }

    /**
     * Open a business profile.
     */
    public function store(Request $request, array $params): array
    {
        $this->requireSchema();
        $profile = BusinessService::createProfile($this->userId(), $request->all());

        return ['profile' => $profile, '_status' => 201];
    }

    /**
     * One profile with its catalogue and its portfolio.
     */
    public function show(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        $userId = $this->userId();

        $profile = BusinessService::forActor($profileId, $userId);

        return [
            'profile' => $profile,
            'products' => BusinessService::products($profileId, $userId),
            'portfolio' => BusinessService::portfolio($profileId, $userId),
            'customers' => BusinessService::customers($profileId, $userId),
            'staff' => BusinessService::staff($profileId, $userId),
            'projects' => BusinessService::projects($profileId, $userId),
            'appointments' => BusinessService::appointments($profileId, $userId),
            'documents' => BusinessService::documents($profileId, $userId),
        ];
    }

    /**
     * Change the details of a profile.
     */
    public function update(Request $request, array $params): array
    {
        $this->requireSchema();
        $profile = BusinessService::updateProfile((int) $params['id'], $this->userId(), $request->all());

        return ['profile' => $profile];
    }

    /**
     * Delete a profile.
     */
    public function destroy(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteProfile((int) $params['id'], $this->userId());

        return ['deleted' => true];
    }

    /**
     * Send a profile for review.
     */
    public function submit(Request $request, array $params): array
    {
        $this->requireSchema();
        $profile = BusinessService::submitForReview((int) $params['id'], $this->userId());

        return ['profile' => $profile];
    }

    /* ------------------------------------------------------------------ */
    /* The catalogue                                                         */
    /* ------------------------------------------------------------------ */

    public function catalogue(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::products($profileId, $this->userId())];
    }

    public function addCatalogueItem(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addProduct((int) $params['id'], $this->userId(), $request->all());

        return ['item' => $result, '_status' => 201];
    }

    public function updateCatalogueItem(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateProduct((int) $params['productId'], $this->userId(), $request->all());

        return ['item' => $result];
    }

    public function deleteCatalogueItem(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteProduct((int) $params['productId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* The portfolio                                                         */
    /* ------------------------------------------------------------------ */

    public function portfolio(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::portfolio($profileId, $this->userId())];
    }

    public function addPortfolioItem(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addPortfolioItem((int) $params['id'], $this->userId(), $request->all());

        return ['item' => $result, '_status' => 201];
    }

    public function updatePortfolioItem(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updatePortfolioItem((int) $params['itemId'], $this->userId(), $request->all());

        return ['item' => $result];
    }

    public function deletePortfolioItem(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deletePortfolioItem((int) $params['itemId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Customers                                                             */
    /* ------------------------------------------------------------------ */

    public function customers(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::customers($profileId, $this->userId())];
    }

    public function addCustomer(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addCustomer((int) $params['id'], $this->userId(), $request->all());

        return ['customer' => $result, '_status' => 201];
    }

    public function updateCustomer(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateCustomer((int) $params['customerId'], $this->userId(), $request->all());

        return ['customer' => $result];
    }

    public function deleteCustomer(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteCustomer((int) $params['customerId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Staff                                                                 */
    /* ------------------------------------------------------------------ */

    public function staff(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::staff($profileId, $this->userId())];
    }

    public function addStaff(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addStaff((int) $params['id'], $this->userId(), $request->all());

        return ['staff' => $result, '_status' => 201];
    }

    public function updateStaff(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateStaff((int) $params['staffId'], $this->userId(), $request->all());

        return ['staff' => $result];
    }

    public function deleteStaff(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteStaff((int) $params['staffId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* Projects and their tasks                                             */
    /* ------------------------------------------------------------------ */

    public function projects(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::projects($profileId, $this->userId())];
    }

    public function addProject(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addProject((int) $params['id'], $this->userId(), $request->all());

        return ['project' => $result, '_status' => 201];
    }

    public function updateProject(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateProject((int) $params['projectId'], $this->userId(), $request->all());

        return ['project' => $result];
    }

    public function deleteProject(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteProject((int) $params['projectId'], $this->userId());

        return ['deleted' => true];
    }

    public function tasks(Request $request, array $params): array
    {
        $this->requireSchema();
        $projectId = (int) $params['projectId'];
        $tasks = BusinessService::tasks($projectId, $this->userId());

        return ['items' => $tasks];
    }

    public function addTask(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addTask((int) $params['projectId'], $this->userId(), $request->all());

        return ['task' => $result, '_status' => 201];
    }

    public function updateTask(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateTask((int) $params['taskId'], $this->userId(), $request->all());

        return ['task' => $result];
    }

    public function deleteTask(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteTask((int) $params['taskId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* The schedule                                                          */
    /* ------------------------------------------------------------------ */

    public function schedule(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::appointments($profileId, $this->userId())];
    }

    public function addAppointment(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::addAppointment((int) $params['id'], $this->userId(), $request->all());

        return ['appointment' => $result, '_status' => 201];
    }

    public function updateAppointment(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::updateAppointment((int) $params['appointmentId'], $this->userId(), $request->all());

        return ['appointment' => $result];
    }

    public function deleteAppointment(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteAppointment((int) $params['appointmentId'], $this->userId());

        return ['deleted' => true];
    }

    /* ------------------------------------------------------------------ */
    /* The documents                                                         */
    /* ------------------------------------------------------------------ */

    public function documents(Request $request, array $params): array
    {
        $this->requireSchema();
        $profileId = (int) $params['id'];
        BusinessService::forActor($profileId, $this->userId());

        return ['items' => BusinessService::documents($profileId, $this->userId())];
    }

    public function addDocument(Request $request, array $params): array
    {
        $this->requireSchema();
        $document = BusinessService::addDocument((int) $params['id'], $this->userId(), $request->all());

        return ['document' => $document, '_status' => 201];
    }

    public function showDocument(Request $request, array $params): array
    {
        $this->requireSchema();
        $document = BusinessService::document((int) $params['documentId'], $this->userId());

        return ['document' => $document];
    }

    public function updateDocument(Request $request, array $params): array
    {
        $this->requireSchema();
        $document = BusinessService::updateDocument((int) $params['documentId'], $this->userId(), $request->all());

        return ['document' => $document];
    }

    public function deleteDocument(Request $request, array $params): array
    {
        $this->requireSchema();
        BusinessService::deleteDocument((int) $params['documentId'], $this->userId());

        return ['deleted' => true];
    }

    /**
     * The PDF of a document.
     *
     * The file is written outside the web root and streamed from there, so
     * it is never addressable by a URL of its own.
     */
    public function documentPdf(Request $request, array $params): void
    {
        $this->requireSchema();
        $documentId = (int) $params['documentId'];
        $document = BusinessService::document($documentId, $this->userId());

        $bytes = DocumentPdf::render($document);

        $directory = rtrim(ImageProcessor::storageRoot(), '/') . '/business';
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $name = 'doc-' . $documentId . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $document['kind']) . '.pdf';
        $path = $directory . '/' . $name;
        @file_put_contents($path, $bytes);

        if (!is_file($path)) {
            throw HttpException::internal('The PDF could not be written to the storage area.');
        }

        Response::file($path, 'application/pdf', [
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
        ], true);
    }

    /* ------------------------------------------------------------------ */
    /* The slots                                                             */
    /* ------------------------------------------------------------------ */

    public function slots(Request $request, array $params): array
    {
        $this->requireSchema();
        return BusinessService::slots($this->userId());
    }

    public function paySlot(Request $request, array $params): array
    {
        $this->requireSchema();
        $slots = BusinessService::paySlot((int) $params['id'], $this->userId());

        return ['slots' => $slots];
    }

    /* ------------------------------------------------------------------ */
    /* The public page                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * The public shape of a business.
     */
    public function publicProfile(Request $request, array $params): array
    {
        $this->requireSchema();
        $profile = BusinessService::publicProfile((string) $params['slug']);
        BusinessService::recordView((int) $profile['id'], Auth::id(), 'app');

        return ['profile' => $profile];
    }

    /**
     * Open a chat with the owner of a business.
     */
    public function message(Request $request, array $params): array
    {
        $this->requireSchema();
        $profile = BusinessService::forActor((int) $params['id'], $this->userId());
        $ownerId = (int) $profile['owner_user_id'];

        $conversation = ConversationService::findOrCreateDirect($this->userId(), $ownerId);

        return ['conversation_id' => (int) $conversation['id']];
    }

    /* ------------------------------------------------------------------ */
    /* The administrator                                                     */
    /* ------------------------------------------------------------------ */

    public function adminProfiles(Request $request, array $params): array
    {
        $this->requireSchema();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $result = BusinessService::adminProfiles($request->all(), $limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    public function adminReview(Request $request, array $params): array
    {
        $this->requireSchema();
        $action = strtolower((string) $request->input('action', ''));
        $note = $request->input('note');
        $profile = BusinessService::reviewProfile(
            (int) $params['id'],
            $action,
            $note === null ? null : (string) $note,
            $this->userId()
        );

        return ['profile' => $profile];
    }

    public function adminSlots(Request $request, array $params): array
    {
        $this->requireSchema();
        ['limit' => $limit, 'offset' => $offset] = $this->pagination($request, 25, 100);
        $result = BusinessService::adminSlots($limit, $offset);

        return $this->collection($result['items'], $result['total'], $limit, $offset);
    }

    public function adminGrantSlot(Request $request, array $params): array
    {
        $this->requireSchema();
        $userId = (int) $request->input('user_id', 0);
        $price = $request->input('price_units');
        $note = (string) $request->input('note', '');

        $slot = BusinessService::grantSlot(
            $userId,
            $price === null || $price === '' ? null : (int) $price,
            $this->userId(),
            $note
        );

        return ['slot' => $slot, '_status' => 201];
    }

    public function adminRevokeSlot(Request $request, array $params): array
    {
        $this->requireSchema();
        $result = BusinessService::revokeSlot((int) $params['id'], $this->userId());

        return $result;
    }
}
