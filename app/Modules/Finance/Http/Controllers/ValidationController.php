<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\ValidationService;
use App\Modules\Finance\Http\Requests\ValidatePaymentRequest;
use App\Modules\Finance\Http\Requests\RejectPaymentRequest;
use Illuminate\Http\Request;

class ValidationController extends Controller
{
    protected $validationService;

    public function __construct(ValidationService $validationService)
    {
        $this->validationService = $validationService;
    }

    /**
     * Liste les paiements en attente de validation
     */
    public function getPendingPayments(Request $request)
    {
        try {
            $filters = $request->only(['search', 'page', 'per_page', 'status']);
            $payments = $this->validationService->getPendingPayments($filters);
            $counts = $this->validationService->getCounts($filters['search'] ?? null);
            
            return response()->json([
                'success' => true,
                'data' => $payments,
                'counts' => $counts
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des paiements',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Valide un paiement
     */
    public function validatePayment(ValidatePaymentRequest $request, $paymentId)
    {
        try {
            $result = $this->validationService->validatePayment($paymentId, $request->validated());
            
            return response()->json([
                'success' => true,
                'message' => 'Paiement validé avec succès',
                'data' => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la validation du paiement',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Rejette un paiement
     */
    public function rejectPayment(RejectPaymentRequest $request, $paymentId)
    {
        try {
            $result = $this->validationService->rejectPayment($paymentId, $request->validated());
            
            return response()->json([
                'success' => true,
                'message' => 'Paiement rejeté avec succès',
                'data' => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du rejet du paiement',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Télécharge ou affiche une quittance (inline pour PDF/image, download sinon)
     */
    public function downloadReceipt($paymentId)
    {
        try {
            $receipt = $this->validationService->getReceiptFile($paymentId);

            $ext  = strtolower(pathinfo($receipt['path'], PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'pdf'  => 'application/pdf',
                'jpg', 'jpeg' => 'image/jpeg',
                'png'  => 'image/png',
                default => 'application/octet-stream',
            };

            // PDF et images : affichage inline dans le navigateur / iframe
            if (in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                return response()->file($receipt['path'], [
                    'Content-Type'        => $mime,
                    'Content-Disposition' => 'inline; filename="' . $receipt['filename'] . '"',
                ]);
            }

            return response()->download($receipt['path'], $receipt['filename']);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du téléchargement de la quittance',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}