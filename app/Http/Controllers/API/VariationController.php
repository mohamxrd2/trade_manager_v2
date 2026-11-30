<?php

namespace App\Http\Controllers\API;

use App\Exceptions\BarcodeException;
use App\Http\Controllers\Concerns\UsesRequestLocale;
use App\Http\Controllers\Controller;
use App\Services\BarcodeService;
use App\Support\ActivityLogger;
use App\Support\CurrentAccount;
use App\Support\Permissions;
use App\Models\Article;
use App\Models\InvoiceItem;
use App\Models\Transaction;
use App\Models\Variation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class VariationController extends Controller
{
    use UsesRequestLocale;

    /**
     * Display a listing of the variations for the authenticated user.
     */
    public function index(): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_VIEW)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            // Récupérer toutes les variations des articles de l'utilisateur connecté
            $variations = Variation::whereHas('article', function ($query) {
                $query->where('user_id', CurrentAccount::id());
            })
            ->withSum('transactions', 'quantity')
            ->with([
                'article' => function ($query) {
                    $query->withSum('transactions', 'quantity')
                          ->with('user.settings') // Charger les settings pour le calcul de low_stock
                          ->select('id', 'name', 'type', 'sale_price', 'quantity', 'image', 'user_id');
                }
            ])
            ->orderBy('created_at', 'desc')
            ->get();

            return response()->json([
                'success' => true,
                'message' => 'Variations récupérées avec succès',
                'data' => $variations
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des variations',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified variation.
     */
    public function show(string $id): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_VIEW)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            $variation = Variation::whereHas('article', function ($query) {
                $query->where('user_id', CurrentAccount::id());
            })
            ->withSum('transactions', 'quantity')
            ->with([
                'article' => function ($query) {
                    $query->withSum('transactions', 'quantity')
                          ->with('user.settings') // Charger les settings pour le calcul de low_stock
                          ->select('id', 'name', 'type', 'sale_price', 'quantity', 'image', 'user_id');
                }
            ])
            ->find($id);

            if (!$variation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Variation non trouvée'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Variation récupérée avec succès',
                'data' => $variation
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération de la variation',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created variation.
     */
    public function store(Request $request): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_EDIT)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            $validator = Validator::make($request->all(), [
                'article_id' => 'required|string|exists:articles,id',
                'name' => 'required|string|max:255',
                'quantity' => 'required|integer|min:0',
                'price' => 'required|numeric|min:0.01',
                'cost_price' => 'nullable|numeric|min:0',
                'image' => 'nullable|string|max:255',
                'image_media_id' => 'nullable|uuid',
                'barcode' => 'nullable|string|max:64',
            ],[
                'article_id.required' => 'L\'article est obligatoire',
                'article_id.string' => 'L\'article doit être une chaîne de caractères',
                'article_id.exists' => 'L\'article n\'existe pas',
                'name.required' => 'Le nom de la variation est obligatoire',
                'name.string' => 'Le nom de la variation doit être une chaîne de caractères',
                'name.max' => 'Le nom de la variation ne peut pas dépasser 255 caractères',
                'quantity.required' => 'La quantité est obligatoire',
                'quantity.integer' => 'La quantité doit être un nombre entier',
                'quantity.min' => 'La quantité doit être supérieure ou égale à 0',
                'price.required' => 'Le prix de la variation est obligatoire',
                'price.numeric' => 'Le prix doit être un nombre',
                'price.min' => 'Le prix doit être supérieur à 0',
                'image.string' => 'L\'image doit être une chaîne de caractères',
                'image.max' => 'Le nom de l\'image ne peut pas dépasser 255 caractères',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Vérifier que l'article existe et appartient à l'utilisateur
            $article = Article::where('id', $request->article_id)
                ->where('user_id', CurrentAccount::id())
                ->first();

            if (!$article) {
                return response()->json([
                    'success' => false,
                    'message' => 'Article non trouvé ou non autorisé'
                ], 403);
            }

            // Vérifier que l'article est de type 'variable'
            if ($article->type !== 'variable') {
                return response()->json([
                    'success' => false,
                    'message' => 'Les variations ne peuvent être ajoutées qu\'aux articles de type "variable"'
                ], 400);
            }

            // Vérifier si une variation avec le même nom (insensible à la casse et aux
            // espaces) existe déjà pour cet article — reflète l'index unique partiel
            // (article_id, lower(trim(name))) WHERE deleted_at IS NULL.
            $normalizedName = mb_strtolower(trim($request->name));
            $existingVariation = Variation::where('article_id', $request->article_id)
                ->whereRaw('lower(trim(name)) = ?', [$normalizedName])
                ->first();

            if ($existingVariation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Une variation avec ce nom existe déjà pour cet article'
                ], 400);
            }

            // Pas de plafond lié à article.quantity : une variation peut être
            // ajoutée à tout moment, sans limite liée à une "quantité initiale"
            // de l'article (ce plafond est supprimé — l'article.quantity est
            // désormais un cache calculé, pas une borne).
            $this->useRequestLocale($request);
            $barcodes = app(BarcodeService::class);
            $barcode = $barcodes->clean($request->input('barcode'));

            $variation = DB::transaction(function () use ($request, $article, $barcodes, $barcode) {
                if ($barcode !== null) {
                    $barcodes->lockAccount($article->user_id);
                    $barcodes->assertAvailable($article->user_id, $barcode);
                }

                return Variation::create([
                    'article_id' => $request->article_id,
                    'name' => trim($request->name),
                    'quantity' => $request->quantity,
                    'price' => $request->price,
                    // Prix d'achat : seulement avec stock.costs (sinon ignoré).
                    'cost_price' => Variation::viewerSeesCosts() ? $request->cost_price : null,
                    'image' => $request->image,
                    'barcode' => $barcode,
                ]);
            });

            $mediaService = app(\App\Services\MediaService::class);
            if ($media = $mediaService->claim($request->input('image_media_id'), \App\Support\CurrentAccount::id(), 'variation')) {
                $mediaService->attach($media, 'variation', $variation->id, [[$variation, 'image_media_id', 'image']]);
            }

            // Charger les relations nécessaires pour les accessors
            $variation->load('article.user.settings');

            return response()->json([
                'success' => true,
                'message' => 'Variation ajoutée avec succès',
                'data' => $variation
            ], 201);

        } catch (BarcodeException $e) {
            return $e->toResponse();
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la création de la variation',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified variation.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_EDIT)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            $variation = Variation::find($id);

            if (!$variation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Variation non trouvée'
                ], 404);
            }

            // Vérifier que l'article parent appartient à l'utilisateur
            $article = Article::where('id', $variation->article_id)
                ->where('user_id', CurrentAccount::id())
                ->first();

            if (!$article) {
                return response()->json([
                    'success' => false,
                    'message' => 'Article non trouvé ou non autorisé'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:255',
                'quantity' => 'required|integer|min:0',
                'price' => 'required|numeric|min:0.01',
                'cost_price' => 'nullable|numeric|min:0',
                'image' => 'nullable|string|max:255',
                'barcode' => 'nullable|string|max:64',
            ], [
                'price.required' => 'Le prix de la variation est obligatoire',
                'price.numeric' => 'Le prix doit être un nombre',
                'price.min' => 'Le prix doit être supérieur à 0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Vérifier si une autre variation avec le même nom (insensible à la casse
            // et aux espaces) existe déjà pour cet article
            $normalizedName = mb_strtolower(trim($request->name));
            $existingVariation = Variation::where('article_id', $variation->article_id)
                ->whereRaw('lower(trim(name)) = ?', [$normalizedName])
                ->where('id', '!=', $id)
                ->first();

            if ($existingVariation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Une variation avec ce nom existe déjà pour cet article'
                ], 400);
            }

            $previousPrice = $variation->price;

            // Pas de plafond lié à article.quantity (supprimé).
            $updateData = [
                'name' => trim($request->name),
                'quantity' => $request->quantity,
                'price' => $request->price,
            ];

            // Prix d'achat : modifié seulement s'il est ENVOYÉ et avec stock.costs.
            // Une modification sans ce champ (le web n'en envoie jamais, un
            // caissier n'y a pas droit) ne l'efface plus.
            if ($request->exists('cost_price') && Variation::viewerSeesCosts()) {
                $updateData['cost_price'] = $request->cost_price;
            }

            // Comme pour l'article : la photo n'est touchée que si « image » est envoyée.
            if ($request->exists('image')) {
                $updateData['image'] = $request->image;
            }

            // Code-barre : modifié seulement s'il est envoyé (vide = retiré).
            $barcodes = app(BarcodeService::class);
            $barcode = null;
            if ($request->exists('barcode')) {
                $this->useRequestLocale($request);
                $barcode = $barcodes->clean($request->input('barcode'));
                $updateData['barcode'] = $barcode;
            }

            DB::transaction(function () use ($variation, $article, $updateData, $barcodes, $barcode) {
                if ($barcode !== null) {
                    $barcodes->lockAccount($article->user_id);
                    $barcodes->assertAvailable($article->user_id, $barcode, exceptVariationId: $variation->id);
                }
                $variation->update($updateData);
            });

            if (bccomp((string) $previousPrice, (string) $request->price, 2) !== 0) {
                ActivityLogger::log(Auth::id(), 'variation.price_changed', Variation::class, $variation->id, [
                    'from' => $previousPrice,
                    'to' => $request->price,
                ]);
            }

            // Charger les relations nécessaires pour les accessors
            $variation->load('article.user.settings');

            return response()->json([
                'success' => true,
                'message' => 'Variation modifiée avec succès',
                'data' => $variation
            ]);

        } catch (BarcodeException $e) {
            return $e->toResponse();
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la modification de la variation',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified variation.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (Auth::user()->cannot(Permissions::STOCK_EDIT)) {
            return response()->json(['success' => false, 'message' => 'Non autorisé'], 403);
        }

        try {
            $variation = Variation::find($id);

            if (!$variation) {
                return response()->json([
                    'success' => false,
                    'message' => 'Variation non trouvée'
                ], 404);
            }

            // Vérifier que l'article parent appartient à l'utilisateur
            $article = Article::where('id', $variation->article_id)
                ->where('user_id', CurrentAccount::id())
                ->first();

            if (!$article) {
                return response()->json([
                    'success' => false,
                    'message' => 'Article non trouvé ou non autorisé'
                ], 403);
            }

            // Interdit de supprimer la dernière variation active d'un article
            // variable — un article variable doit toujours avoir au moins une
            // variation pour porter son stock/prix.
            $activeVariationsCount = Variation::where('article_id', $article->id)->count();
            if ($activeVariationsCount <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Impossible de supprimer la dernière variation de cet article'
                ], 422);
            }

            // Un stock restant ne peut pas disparaître silencieusement : il faut
            // une confirmation explicite (le frontend l'affiche comme une boîte
            // de dialogue nommant la quantité et sa valeur).
            $remaining = $variation->remaining_quantity;
            $confirmed = filter_var($request->input('confirm', false), FILTER_VALIDATE_BOOLEAN);

            if ($remaining > 0 && !$confirmed) {
                return response()->json([
                    'success' => false,
                    'message' => "Cette variation contient encore {$remaining} unité(s). Videz le stock ou confirmez l'archivage.",
                    'remaining_quantity' => $remaining,
                ], 422);
            }

            $hasHistory = Transaction::where('variable_id', $variation->id)->exists()
                || InvoiceItem::where('variation_id', $variation->id)->exists();

            if ($hasHistory) {
                // Historique de ventes/factures à préserver : archive seulement.
                $variation->delete();
                $message = 'Variation archivée avec succès';
            } else {
                // Rien ne la référence : suppression réelle, pas d'historique à perdre.
                $variation->forceDelete();
                $message = 'Variation supprimée avec succès';
            }

            // La suppression déclenche aussi l'observer (resync de l'article) ;
            // pour un forceDelete, Eloquent déclenche toujours l'évènement
            // 'deleted' avant de retirer la ligne.
            return response()->json([
                'success' => true,
                'message' => $message
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la suppression de la variation',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}