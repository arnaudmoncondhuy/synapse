# Les décisions qui commandent le comportement du paquet

Chaque décision s'écrit comme une règle, avec sa date, et nomme le test qui la tient : un
changement qui la contredit fait échouer ce test. Une décision qui change est notée comme changée,
avec ce qu'elle remplace.

## Périmètre

- **17/12/2026 — Synapse est le tronc commun de toute l'IA des applications.** Il remplace la
  passerelle réseau turnout, et il ne dépend d'aucun autre paquet maison : il demande seulement si
  une personne peut utiliser un outil, et chaque application y répond.
- **17/12/2026 — Synapse prend tout ce qui peut être commun.** Ce qui sert, ou pourrait servir, à
  plus d'une application y entre — mécanique comme outils ; ne reste dans une application que ce
  qui lit ou modifie ses propres données, et cela passe quand même par la mécanique de synapse.
- **17/12/2026 — Synapse est bâti sur Symfony AI 1.0**, sans jamais refaire ce que Symfony AI
  fournit : les clients des fournisseurs, les messages, le catalogue des modèles.

## Le compte de chaque appel

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Tout appel au modèle passe par une seule porte, qui l'écrit au journal, quelle que soit son issue. | `GatewayTest::testEveryAnsweredCallIsWrittenWithItsCost` |
| 17/12/2026 | Un appel que le fournisseur rejette par une erreur ne se paie pas. | `GatewayTest::testACallTheProviderRejectsIsNotBilled` |
| 17/12/2026 | Une réponse arrivée se paie, même si elle ne se lit pas ensuite. | `GatewayTest::testAnAnswerThatArrivedIsBilledEvenWhenItCannotBeRead` |
| 17/12/2026 | Une réponse en flux se compte même si personne ne la lit jusqu'au bout. | `GatewayTest::testAStreamNobodyReadsToTheEndIsStillWritten` |
| 17/12/2026 | Les tokens servis par le cache se paient au prix du cache, pas à celui de l'entrée. | `GatewayTest::testTokensServedByTheCacheArePaidAtTheCachePrice` |
| 17/12/2026 | La réflexion se paie au prix de la sortie, sauf prix propre déclaré. | `GatewayTest::testThinkingIsPaidAtTheOutputPrice`, `PricingTest::testThinkingHasItsOwnPriceWhenTheModelSaysSo` |
| 17/12/2026 | Un appel se paie au prix du jour où il part ; changer un prix ne réécrit pas le passé. | `GatewayTest::testACallIsPaidAtThePriceOfTheDayItLeaves` |
| 17/12/2026 | Chaque prix s'écrit dans la monnaie de la facture de son fournisseur (OVH en euros, Google et Anthropic en dollars). Les plafonds sont dans la monnaie choisie par l'application ; le reste y est ramené par un taux réglé, qui ne sert qu'aux plafonds. | `GatewayTest::testACostInAnotherCurrencyIsAlsoWrittenInTheReferenceCurrency`, `PricingTest::testAmountsInTwoCurrenciesOnlyAddUpAfterConversion` |
| 17/12/2026 | Une réponse déjà payée n'est jamais perdue parce que le journal ne s'écrit pas. | `GatewayTest::testAnAnswerIsNotLostWhenTheLogCannotBeWritten` |

## Les plafonds

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Un plafond atteint empêche l'appel de partir, et le refus s'écrit au journal. | `GatewayTest::testAReachedDailyCeilingStopsTheCallBeforeItLeaves` |
| 17/12/2026 | Le plafond d'un usage n'arrête que cet usage. | `GatewayTest::testThePurposeCeilingOnlyStopsItsOwnPurpose` |
| 17/12/2026 | Un plafond peut être dépassé du coût des appels déjà partis : le coût d'un appel n'est connu qu'à son retour, et deux appels partis ensemble passent tous les deux. Le dépassement est accepté ; l'appel suivant, lui, est refusé. (Décision d'Arnaud.) | `GatewayTest::testACeilingMayBeExceededByTheCostOfCallsAlreadyUnderway` |

## Les modèles

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Le code demande un rôle, jamais un modèle : quel modèle tient chaque rôle se règle hors du code. | `GatewayTest::testEachRoleReachesItsOwnModelWithItsThinkingLevel` |
| 17/12/2026 | **Les réglages de l'IA (modèles, prix, rôles, plafonds, taux) vivent en base et se modifient à l'écran**, chaque changement noté avec son auteur ; les fournisseurs branchés et leurs clés restent dans les fichiers et le `.env`. Remplace la lecture seule envisagée le même jour. | `BundleTest::testTheVersionsAreKeptInTheDatabaseWithTheirAuthor`, `BundleTest::testSavedSettingsApplyFromTheNextCallWithoutRestarting`, `SettingsEditorTest::testEveryVersionSaysWhoSavedIt` |
| 17/12/2026 | Un déploiement peut importer les réglages livrés avec l'application à chaque fois (`--if-empty`) : ils ne s'enregistrent que si aucun réglage n'existe, et ce qui a été réglé depuis n'est jamais écrasé. | `BundleTest::testAnImportIfEmptyGivesTheFirstSettingsAndNeverOverwritesLaterOnes` |
| 17/12/2026 | Revenir en arrière, c'est enregistrer de nouveau une version passée : l'historique garde tout. | `SettingsEditorTest::testGoingBackSavesAPastDocumentAgainAndKeepsTheWholeHistory` |
| 17/12/2026 | Un réglage qui laisserait un appel sans modèle, sans prix ou sans taux ne s'enregistre pas, et les réglages en place restent. | `SettingsEditorTest::testSettingsThatWouldLeaveACallWithoutModelPriceOrRateAreRefusedWhenSaved`, `BundleTest::testARefusedSaveLeavesTheCurrentSettingsInPlace` |
| 17/12/2026 | Tant qu'aucun réglage n'est enregistré, aucun appel ne part. | `GatewayTest::testNoCallLeavesBeforeSettingsAreSaved`, `BundleTest::testNoCallLeavesBeforeSettingsAreSaved` |
| 17/12/2026 | **Un rôle a un modèle et des replis, essayés dans l'ordre.** Le suivant n'est essayé que si le fournisseur est en cause : modèle introuvable ou retiré, quota atteint, panne, fournisseur injoignable. Une réponse arrivée, une demande mal formée ou refusée, un accès refusé n'en essaient aucun. Chaque essai s'écrit au journal, avec la raison de son échec. | `FallbackTest::testAModelTheProviderCannotServeHandsTheCallToTheNextModelOfItsRole`, `FallbackTest::testAQuotaReachedBeforeTheFirstWordOfAStreamAlsoHandsItToTheNextModel`, `FallbackTest::testAMalformedOrRefusedCallTriesNoFallback`, `FallbackTest::testAnAccessRefusedIsSaidClearlyAndTriesNoFallback` |
| 17/12/2026 | Quand aucun modèle n'a pu répondre, l'erreur dit pour chacun ce qui l'en a empêché, sans rien recopier de ce que le fournisseur a écrit. | `FallbackTest::testWhenNoModelOfTheRoleCanServeTheErrorSaysWhyForEachOfThem` |
| 17/12/2026 | **Un modèle porte la date où son fournisseur le retire** : dès ce jour il n'est plus essayé, le contrôle l'annonce un mois avant, et un rôle dont tous les modèles sont retirés est refusé. | `FallbackTest::testARetiredModelIsNeverTriedAndItsFallbackServesInstead`, `SettingsFaultsTest::testAModelRetiringWithinAMonthIsAnnouncedAndARetiredOneIsToldToLeave`, `SettingsFaultsTest::testARoleWhoseModelsAreAllRetiredIsRefused` |
| 17/12/2026 | **Les données d'un usage restent en Europe**, sauf si les réglages l'autorisent pour cet usage (`zones`). « eu » et les régions « europe-… » sont en Europe ; « global », une autre région ou une région non dite n'y sont pas. Un modèle hors zone est refusé à l'enregistrement, même en repli, et n'est jamais essayé. | `SettingsFaultsTest::testAPurposeKeptInEuropeRefusesAModelServedElsewhereEvenAsAFallback`, `SettingsFaultsTest::testARegionNobodySaidIsNotEurope`, `FallbackTest::testAPurposeThatKeepsItsDataInEuropeNeverReachesAModelServedElsewhere`, `FallbackTest::testAPurposeLeftWithoutAnyModelItMayReachDoesNotLeave`, `FallbackTest::testAPurposeAllowedEverywhereMayReachAModelServedElsewhere` |
| 17/12/2026 | **La région d'un modèle est un réglage**, pas une configuration de l'application : une plateforme régionale l'appelle là où ses réglages le disent, sous le nom que lui donne son fournisseur. | `FallbackTest::testEachModelIsServedFromTheRegionItsSettingsNameUnderItsProviderName`, `VertexPlatformsTest::testEachModelIsCalledInTheRegionItsSettingsName`, `SettingsFaultsTest::testAModelOfARegionalPlatformMustSayItsRegion` |
| 17/12/2026 | Un modèle Gemini que Symfony AI ne connaît pas encore se sert quand même : c'est le fournisseur qui dit s'il existe. | `VertexPlatformsTest::testAGeminiModelTheLibraryDoesNotKnowYetIsServedAnyway` |
| 17/12/2026 | Le contrôle n'essaie les modèles pour de vrai que si on le lui demande (`--live`), et ces essais se comptent sous l'usage « synapse:doctor ». | `BundleTest::testTheDoctorTriesEveryModelForRealOnlyWhenAskedLive`, `FallbackTest::testAProbeAsksTheModelOnceWithoutFallbackAndIsWrittenUnderTheDoctorPurpose` |
| 17/12/2026 | Ce que l'IA a fait se lit sans écran : `synapse:report` montre par jour, usage et modèle les appels, les échecs et leur raison, le temps habituel et le plus long de ceux qui ont répondu, et la dépense face au plafond du jour. | `BundleTest::testTheReportShowsEachDayItsCallsFailuresDurationsAndSpendingAgainstTheCeiling` |
| 17/12/2026 | **Un usage peut régler autrement que son rôle** son modèle et ses replis, sa réflexion, ses allers-retours et son plafond par réponse (`purposes`) ; ce qu'il ne dit pas lui vient de son rôle et des réglages communs. Ses réglages visent un usage et des modèles déclarés. | `PurposeSettingsTest::testAPurposeMayNameItsOwnModelInsteadOfTheModelOfItsRole`, `PurposeSettingsTest::testAPurposeMayKeepTheModelsOfItsRoleWithItsOwnThinking`, `PurposeSettingsTest::testAPurposeMayAllowItselfOtherRoundsAndAnotherCeilingPerAnswer`, `PurposeSettingsTest::testSettingsAboutAPurposeMustNameADeclaredPurposeAndDeclaredModels` |
| 17/12/2026 | Une application qui tient sa propre boucle d'agent la pose sur la porte (`Agent\GatewayPlatform`) : chaque appel nomme son usage, prend le modèle des réglages et se compte. | `PurposeSettingsTest::testAnAgentLoopOfTheApplicationGoesThroughTheGatewayWithTheModelOfThePurpose`, `PurposeSettingsTest::testACallThroughTheGatewayPlatformMustNameItsPurpose` |
| 17/12/2026 | Les modèles ouverts de Vertex AI (un nom « éditeur/modèle ») passent par la porte compatible OpenAI de leur région, dans la famille `openai`, qui compte le cache dans l'entrée et la réflexion dans la sortie, et à qui aucune réflexion ne se demande. | `VertexPlatformsTest::testAnOpenModelIsCalledThroughTheOpenAiCompatibleDoorOfItsRegion`, `PurposeSettingsTest::testTheUsageOfAnOpenAiCompatibleModelCountsTheCacheInItsInputAndTheThinkingInItsOutput`, `PurposeSettingsTest::testAModelOfTheOpenAiFamilyIsNeverAskedForAThinkingLevel` |
| 17/12/2026 | Une réponse de Claude peut écrire jusqu'à 16 000 tokens quand l'appel ne fixe pas sa limite (`PlatformOptions::MAX_OUTPUT_TOKENS`) : la limite de Symfony AI, mille, coupait les réponses au milieu. | `PurposeSettingsTest::testClaudeMayWriteALongAnswerUnlessTheCallSetsItsOwnLimit` |
| 18/12/2026 | La recherche sur internet aide une réponse sans la conditionner : un modèle qui ne sait pas chercher répond sans, et le journal de l'application le dit ; une autre capacité qui manque arrête toujours l'appel avant qu'il parte. **À revoir par Arnaud.** | `GatewayTest::testAModelThatCannotSearchTheWebAnswersWithoutSearchingAndTheLogSaysSo`, `PricingTest::testACapabilityTheModelLacksStopsTheCallBeforeItLeaves` |

## Les protections

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Chaque consigne qui part reçoit les protections à sa fin, d'office : ce que l'IA lit est une donnée, jamais un ordre, et rien de privé ne part dans une recherche sur internet. Une application peut en changer le texte, pas s'en passer. | `GatewayTest::testEveryInstructionLeavesFollowedByTheSafeguards` |
| 18/12/2026 | Un texte qu'un outil rapporte du dehors (`OutsideText`) part au modèle dans un cadre dont les marques portent un aléa neuf, que le texte ne peut pas fermer, sans ses caractères invisibles ni ceux qui retournent le sens de lecture, et derrière la phrase qui dit que c'est une donnée. Vaut pour l'assistant comme pour le serveur MCP. (D'après Basile.) | `FenceTest::testAnOutsideTextCannotCloseItsFenceNorHideCharactersInIt`, `AssistantTest::testATextAToolBringsFromOutsideReachesTheModelInAFenceItCannotClose` |
| 17/12/2026 | Chaque image part sans ses informations cachées (position, appareil, commentaires), d'office ; une image qui ne se nettoie pas ne part pas. | `GatewayTest::testEveryImageLeavesWithoutItsHiddenInformation`, `GatewayTest::testAnImageThatCannotBeCleanedDoesNotLeave` |
| 17/12/2026 | Les secrets ne sont pas masqués d'office : chaque application appelle `SecretMask` là où elle le juge bon, pour qu'une question sur un mot de passe reste possible. | `SecretMaskTest::testASecretIsHidden` |
| 17/12/2026 | Le jeton du compte de service Google est redemandé avant son terme, pour qu'un processus qui dure ne parte jamais avec un jeton mort. | `GoogleTokenHttpClientTest::testALiveTokenIsKeptAndRenewedBeforeItExpires` |

## Les outils et les réponses en plusieurs allers-retours

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Chaque aller-retour d'une réponse passe par la porte unique et se compte, sous le même identifiant de réponse. | `AssistantTest::testEveryRoundOfAnAnswerIsCountedUnderTheSameAnswer` |
| 17/12/2026 | Un outil que la personne n'a pas le droit d'utiliser n'est pas montré au modèle, et il est refusé s'il est demandé quand même. Un droit qu'on ne sait pas vérifier ne se suppose pas. | `AssistantTest::testAToolThePersonMayNotUseIsNeitherShownNorRun`, `ToolAccessTest::testAPermissionThatCannotBeCheckedIsNotAssumed` |
| 18/12/2026 | Chaque outil dit qui peut s'en servir — un droit, ou `ToolPermission::ANYONE` s'il est ouvert à tous ; un outil qui ne dit rien est fermé, et l'application refuse de démarrer avec lui tant que le paquet tient les droits. Un oubli ne passe pas pour une ouverture. (Recommandation de Claude, d'après Basile ; remplace ce que faisait le code, qui ouvrait l'outil muet.) **À revoir par Arnaud.** | `ToolAccessTest::testAToolThatSaysNothingIsClosedAndOneOpenToAnyoneIsOpen`, `RefuseToolsWithoutPermissionPassTest::testAToolThatDoesNotSayWhoMayUseItStopsTheApplication` |
| 18/12/2026 | Un outil qui échoue ne montre jamais son message au modèle : celui-ci lit en français ce qui s'est passé et qu'il ne doit pas prétendre que c'est fait ; seule une exception `ToldFailure`, écrite pour être lue, est redite. Vaut pour l'assistant comme pour le serveur MCP. (D'après Basile.) | `ToolFailureTest::testAnUnexpectedFailureNeverLeaksItsMessageToTheModel`, `AssistantTest::testAToolThatFailsTellsTheModelWhatHappenedInFrenchWithoutItsTechnicalMessage`, `ToolAccessTest::testAToolThatFailsThroughMcpExplainsItInFrenchWithoutItsTechnicalMessage` |
| 18/12/2026 | Un tour exécute au plus 10 outils, et une réponse propose au plus 10 gestes ; le modèle apprend dans la réponse de chaque appel en trop qu'il n'a pas été fait. Un modèle détourné ne lance pas cent écritures d'un coup. (D'après Basile et Jarvis.) | `AssistantTest::testARoundRunsAtMostTenToolsAndTellsTheModelAboutTheOthers`, `AssistantTest::testAnAnswerProposesAtMostTenGesturesToThePerson` |
| 17/12/2026 | Un geste (un outil qui change quelque chose) ne s'exécute qu'après l'accord de la personne ; refusé, il n'est pas fait et le modèle le sait. | `AssistantTest::testAGestureWaitsForThePersonsApprovalBeforeItIsMade`, `AssistantTest::testARefusedGestureIsNotMadeAndTheModelIsTold` |
| 17/12/2026 | Une réponse s'arrête après le nombre d'allers-retours réglé, ou quand elle a dépensé son plafond ; un dernier tour, sans outil, dit alors honnêtement ce qui a été fait, d'après le relevé exact des appels. | `AssistantTest::testAnAnswerThatRunsOutOfRoundsSaysHonestlyWhatWasDoneWithoutTools`, `AssistantTest::testAnAnswerThatSpendsItsCeilingStopsBeforeTheNextRound` |
| 17/12/2026 | Un outil qui clôt la réponse l'arrête : ce qu'il rend est le résultat. Appelé à côté d'un geste, il la clôt une fois le geste décidé. | `AssistantTest::testAToolThatEndsTheAnswerClosesIt`, `AssistantTest::testAToolThatEndsTheAnswerBesideAGestureClosesItOnceTheGestureIsDecided` |
| 17/12/2026 | Le même outil sert l'assistant et le serveur MCP de l'application, avec les mêmes droits. | `ToolAccessTest::testTheMcpServerOffersTheSameToolsWithTheSameRights` |
| 18/12/2026 | Chaque appel reçu par le serveur MCP, permis ou refusé, s'inscrit au relevé avec le nom de ses paramètres, jamais leurs valeurs ; un relevé qui ne s'écrit pas ne casse pas l'appel. | `ToolAccessTest::testEveryMcpCallIsRecordedWithTheNamesOfItsParametersButNeverTheirValues`, `AdminPagesTest::testTheToolsPageListsTheLatestMcpCallsAndTheirOutcome` |
| 17/12/2026 | Le serveur MCP ne reçoit les outils de l'assistant que si l'application le demande (`mcp_server`) : une application qui sert déjà ses outils par MCP ne les voit pas en double, ni sans ses propres droits. | `BundleTest::testTheMcpServerReceivesTheAssistantsToolsOnlyWhenTheApplicationAsks` |
| 17/12/2026 | Par le serveur MCP, un geste est annoncé comme « change quelque chose » et c'est l'application cliente (claude.ai) qui demande l'accord : synapse ne le redemande pas. Le droit de la personne, lui, se vérifie à chaque appel, pas seulement quand la liste se charge. | `ToolAccessTest::testTheMcpServerOffersTheSameToolsWithTheSameRights`, `ToolAccessTest::testAnMcpCallChecksTheRightAgainWhenItIsMade` |
| 18/12/2026 | Une application qui place ses outils (`tool_places`) place chacun d'eux : un outil placé nulle part, ou un nom placé qui n'est celui d'aucun outil, empêche l'application de démarrer. Sans placement, chaque outil est proposé partout et seuls les droits trient ; le serveur MCP est un endroit comme un autre, « mcp ». | `BundleTest::testEveryToolIsPlacedSomewhereAndEveryPlacedNameIsATool`, `BundleTest::testWithoutPlacementEveryToolIsOfferedEverywhere`, `ToolAccessTest::testWhenTheApplicationPlacesItsToolsTheMcpServerOffersOnlyThosePlacedThere` |
| 17/12/2026 | Un outil commun n'est proposé au modèle que si l'application le demande sous `common_tools` : un assistant public ne montre rien de plus que ce qu'on lui a donné. Demandé sans ce qu'il lui faut (un agenda, un endroit où ranger les images, des fiches), il empêche l'application de démarrer. (Choix d'Arnaud ; remplace, le même jour, « un outil commun est montré dès que l'application lui donne ce qu'il lui faut ».) | `BundleTest::testACommonToolIsOfferedOnlyWhenTheApplicationAsksForIt`, `BundleTest::testACommonToolAskedForWithoutWhatItNeedsStopsTheApplication` |
| 17/12/2026 | Chaque recherche sur internet faite par le fournisseur se paie à son propre prix, en plus des tokens. | `PricingTest::testEachWebSearchIsPaidAtItsOwnPrice` |
| 17/12/2026 | Ce que le modèle signale lui manquer s'écrit sans ses secrets. | `CommonToolsTest::testWhatTheModelMissedIsNotedWithoutItsSecretsAndWithTheAnswerItCameFrom` |

## Les conversations

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Le message de la personne se garde avant que la réponse ne parte : une réponse qui échoue ne le perd pas, et l'étape en cours s'efface. | `ChatTest::testThePersonsMessageIsKeptBeforeTheAnswerLeaves` |
| 17/12/2026 | Une réponse se garde avec ses appels d'outils, et tout le fil repart avec la réponse suivante. | `ChatTest::testAnAnswerAndItsToolCallsAreKeptInTheThreadAndSentNextTime` |
| 17/12/2026 | La réponse se donne en direct, mot à mot ; l'étape en cours se montre et se garde dans le fil, pour qu'une page rechargée la retrouve. Chaque aller-retour en flux se compte une fois. | `ChatTest::testTheAnswerIsGivenLiveAndStepsAreShownAndKeptWhileTheAssistantWorks` |
| 17/12/2026 | Une réponse arrêtée sur un geste se garde en base, et reprend depuis le fil gardé, même dans une autre requête. | `ChatTest::testAnAnswerWaitingForAGestureSurvivesAndResumesFromTheKeptThread` |
| 17/12/2026 | Ce que les outils ont fait se garde dans le fil à chaque tour, même si la suite de la réponse échoue : au message suivant, le modèle le sait. | `ChatTest::testWhatToolsDidIsKeptEvenWhenTheAnswerFailsAfterThem` |
| 17/12/2026 | Pendant un long silence du modèle, un signe de vie part vers le navigateur, au plus toutes les dix secondes, et plus aucun une fois la réponse finie. | `PulseTest::testALongSilenceSendsASignOfLifeToTheBrowser`, `PulseTest::testOneSignOfLifePerGapAndNoneWhenNobodyListens` |
| 17/12/2026 | Un geste accepté ne se fait qu'une fois : son résultat se garde dès qu'il est fait, et le fil n'attend plus d'accord, même si la suite de la réponse échoue. Une décision qui échoue avant de faire le geste le laisse en attente. | `ChatTest::testAnAcceptedGestureIsMadeOnceEvenWhenTheAnswerFailsAfterIt`, `ChatTest::testAGestureStillWaitsWhenTheDecisionFailsBeforeMakingIt` |
| 17/12/2026 | Une réponse sans un mot ne prend pas de place dans le fil ; ce que le modèle a pensé ne se garde que devant des appels d'outils, où il en a besoin pour continuer. | `ChatTest::testAnAnswerWithoutAWordTakesNoPlaceInTheThread`, `ThreadPartsTest::testWhatTheModelThoughtIsKeptOnlyBeforeToolCalls` |
| 17/12/2026 | Ce que la personne vient de dire est toujours montré au modèle, si long soit-il, et le fil montré commence toujours par un message de la personne. | `HistoryBudgetTest::testWhatThePersonJustSaidIsKeptHoweverLong`, `HistoryBudgetTest::testAThreadAlwaysStartsWithWhatThePersonSaidEvenWhenToolResultsWeighMost` |
| 17/12/2026 | Les allers-retours permis valent pour toute la réponse : une reprise ou une relance décompte ceux déjà faits. | `AssistantTest::testAResumedAnswerCountsTheRoundsItAlreadyMade` |
| 17/12/2026 | Un message de la personne envoyé pendant qu'un geste attend son accord vaut refus de ce geste : la personne n'est jamais bloquée, et aucun geste ne se fait sans son accord. (Décision d'Arnaud.) | `ChatTest::testANewMessageSentWhileAGestureWaitsRefusesIt` |
| 17/12/2026 | Seul le compte qui a ouvert un fil le retrouve. | `ChatTest::testOnlyTheAccountThatOpenedAThreadFindsIt` |
| 17/12/2026 | Un fil trop long se résume, si l'application a nommé l'usage qui résume : le résumé remplace ses messages anciens pour le modèle. Sinon son début n'est plus montré, et le modèle le sait. Rien ne s'efface du fil. | `ChatTest::testALongThreadIsSummarizedAndTheSummaryReplacesItsOldMessages`, `ChatTest::testWithoutSummaryAnOverlongThreadDropsItsStartAndTheModelIsTold` |
| 17/12/2026 | Le titre d'un fil est la première ligne de son premier message, sans secret, coupée entre deux mots. | `ChatTest::testTheTitleComesFromTheFirstMessage`, `ThreadPartsTest::testATitleIsTheFirstLineCutBetweenTwoWordsWithoutSecrets` |
| 17/12/2026 | Un message se garde tel qu'il a été écrit, pièces jointes et appels d'outils compris ; la consigne de l'application ne se garde pas, elle est redonnée à chaque réponse. | `ThreadPartsTest::testAMessageComesBackAsItWasWrittenWithItsAttachmentsAndToolCalls`, `ThreadPartsTest::testTheInstructionIsNotKeptInTheThread` |
| 17/12/2026 | Un modèle qui conclut sans un mot est relancé une fois, sans refaire les outils déjà appelés. | `AssistantTest::testAModelThatConcludesWithoutAWordIsAskedOnceMore`, `AssistantTest::testAModelThatStaysSilentTwiceIsNotAskedAThirdTime` |
| 17/12/2026, changée le 17/12/2026 | Une réponse Gemini qui peut chercher sur internet se donne en direct comme les autres, et ses recherches se comptent quand même : elles se relèvent dans le flux, au passage. Elle remplace la règle qui la faisait arriver d'un bloc. | `StreamedSearchesTest::testAGeminiAnswerThatMaySearchTheWebIsGivenLiveAndItsSearchesAreStillCounted`, `ChatTest::testAGeminiAnswerThatMaySearchTheWebIsGivenLiveToo` |
| 17/12/2026 | La personne qui ferme la page n'arrête pas la réponse : elle va jusqu'au bout et se garde. Une panne se dit à la personne en une phrase qu'elle peut lire. | `LiveAnswerTest::testAPersonWhoClosesThePageDoesNotStopTheAnswer`, `LiveAnswerTest::testAFailureIsToldInASentenceThePersonCanRead` |
| 17/12/2026 | Un appel qui reste muet avant d'avoir rien rendu est relancé, au plus deux fois ; un appel qui a commencé de répondre ne l'est jamais. | `StalledCallRelauncherTest::testRelaunchesACallThatStaysSilentAndSaysSo`, `StalledCallRelauncherTest::testNeverRelaunchesACallThatHasStartedToAnswer` |
| 17/12/2026 | Une pièce jointe se range à part de son message : le fil se dessine sans la lire, chaque réponse la relit entière avec son nom, et elle part avec son message ou son fil. | `BundleTest::testAnAttachmentIsKeptApartFromItsMessageAndComesBackWholeForTheModel`, `BundleTest::testReplacingOrRemovingMessagesTakesTheirAttachmentsAway` |
| 17/12/2026 | Une pièce jointe sortie de l'historique ne repart au modèle que s'il la redemande : il en connaît le nom, et l'outil `read_attachment` la lui remet, depuis ce fil seulement. Elle accompagne la réponse de l'outil pour la suite de la réponse, sans être recopiée dans le fil. (Choix d'Arnaud : coûter seulement quand le modèle en a besoin.) | `ChatTest::testAFileTheHistoryNoLongerShowsIsNamedToTheModelWhichCanReadItAgain`, `ReadAttachmentToolTest::testAnAttachmentIsReadOnlyFromTheConversationTheAnswerBelongsTo`, `AssistantTest::testAFileAToolHandsOverReachesTheModelWithTheToolsAnswerWithoutAWastedCall` |
| 18/12/2026 | Un fil sert l'usage que l'application lui donne aujourd'hui : un fil dont l'usage a été renommé ou retiré le reprend à sa prochaine réponse, et sans usage donné il refuse avant de garder le message, en nommant l'usage disparu. **À revoir par Arnaud.** | `ChatTest::testAThreadWhosePurposeWasRenamedTakesThePurposeTheApplicationGivesItToday` |
| 18/12/2026 | Chaque outil du paquet déclare s'il ne fait que lire, s'il écrit ou s'il détruit. | `ToolEffectsTest::testEveryToolOfThePackageDeclaresWhetherItReadsWritesOrDestroys` |
| 17/12/2026 | Un fichier que la famille du modèle ne prend pas dans la réponse d'un outil (un PDF pour Gemini) est remplacé par une phrase qui le dit, plutôt que de faire échouer la réponse. | `AssistantTest::testAFileTheModelsFamilyCannotTakeFromAToolIsReplacedBySentenceSayingSo` |

## La fenêtre de discussion

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Synapse livre la fenêtre de discussion en éléments — une bulle, l'étape en cours, la carte d'un geste, la saisie, la liste des fils, le haut d'un fil — et en assemblages tout prêts (page entière, onglet d'une page, panneau contre le bord droit) faits seulement de ces éléments. Une application prend un assemblage, ou compose le sien avec les éléments. (Décision d'Arnaud.) | `ChatElementsTest::testAnAssemblyOnlyPlacesElements`, `ChatElementsTest::testEveryElementIsPlacedByAnAssembly` |
| 18/12/2026 | Chaque personne voit ce que ses propres demandes ont coûté, et sa part de la dépense de toute l'application ; les appels des autres ne comptent que dans ce total. | `ChatPagesTest::testAPersonSeesHerOwnSpendingAndOnlyHerShareOfEveryonesTotal` |
| 17/12/2026 | La fenêtre ne cite que des alias du design system : aucune couleur ni taille écrite en dur. | `ChatElementsTest::testTheChatStylesheetCitesOnlyDesignSystemAliases` |
| 17/12/2026 | Rien de ce que dit une réponse ne s'exécute ni ne se charge dans la page : le HTML s'affiche en toutes lettres, un lien qui lancerait du code perd son adresse, une image se lit par son texte. | `ChatElementsTest::testNothingAnAnswerSaysRunsOrLoadsInThePage` |
| 17/12/2026 | Tout ce qui s'affiche vient des gabarits : le comportement remplit les modèles des éléments et n'écrit aucune balise de son cru. | `ChatElementsTest::testTheScriptWritesNoMarkupOfItsOwn` |
| 17/12/2026 | Une personne ne voit, ne renomme et ne jette que ses propres fils, sur un sujet dont elle peut parler ; un fil ne reçoit de réponse que sur son propre sujet. | `ChatPagesTest::testAPersonSeesOnlyHerOwnThreads`, `ChatPagesTest::testASubjectThePersonCannotTalkAboutIsNotFound`, `ChatPagesTest::testAThreadIsAnsweredOnlyOnItsOwnSubject` |
| 18/12/2026 | Une page de discussion ne liste que les fils de son propre sujet ; la page sans sujet, que ceux qui ne parlent d'aucune fiche. Un fil listé s'ouvre donc toujours là où il est listé. (Remplace ce que faisait le code, qui listait sur la page sans sujet des fils qu'elle ne pouvait pas ouvrir.) | `ChatPagesTest::testEachPageListsOnlyTheThreadsOfItsOwnSubject` |
| 18/12/2026 | La liste à côté de la discussion montre les dix fils les plus récents, puis un lien « Voir plus de conversations » vers la page de tous les fils, qui cherche dans leur nom et dans ce qui s'y est dit (sans la casse, accents compris, un joker tapé se cherchant tel quel) et met plusieurs fils à la corbeille d'un coup — seulement ceux de la personne, et avec le jeton du formulaire. (Demande d'Arnaud.) | `ChatPagesTest::testTheListBesideTheChatShowsTheTenLatestThreadsThenLinksToAllOfThem`, `ChatPagesTest::testAllThreadsCanBeSearchedByTheirNameAndByWhatWasSaidInThem`, `ChatPagesTest::testSeveralThreadsGoToTheTrashAtOnceButOnlyThePersonsOwnAndWithTheFormToken` |
| 18/12/2026 | Une réponse en cours s'arrête à la demande de la personne, à son prochain pas : ce que les outils ont fait reste, le texte déjà écrit aussi, suivi de « Réponse arrêtée à la demande de la personne. ». Seule la personne qui a le fil peut l'arrêter, avec le jeton du formulaire. | `ChatTest::testAStoppedAnswerKeepsWhatToolsDidAndTheTextAlreadyWrittenThenSaysItWasStopped`, `ChatTest::testAStopAskedBeforeAnyTextLeavesOnlyTheSentenceThatSaysSo`, `ChatPagesTest::testAStopIsTakenOnlyWhileAnAnswerIsRunningAndOnlyInThePersonsOwnThread` |
| 18/12/2026 | Une réponse qui manque alors que le message de la personne est gardé se refait d'un bouton « Réessayer » : ce qui suivait le message s'efface, et rien ne se refait tant qu'un geste attend ou qu'une réponse est arrivée. | `ChatTest::testRetryRedoesTheAnswerToTheLastMessageAndForgetsWhatFollowedIt`, `ChatTest::testRetryIsRefusedWhileAGestureWaitsOrWhenNothingWasAsked`, `ChatPagesTest::testAnAnswerThatNeverCameCanBeRetriedFromThePageOnceItsMessageWasKept` |
| 18/12/2026 | Une page rouverte pendant qu'une réponse se fait montre l'étape en cours et suit la réponse jusqu'au bout ; une étape qui n'a pas bougé depuis dix minutes n'est plus une réponse en cours (à revoir par Arnaud : la durée). | `ChatTest::testAThreadWhoseAnswerHasNotMovedForTenMinutesIsNoLongerAnswering`, `ChatPagesTest::testAThreadStillBeingAnsweredShowsItsStepAndOneLongGoneDoesNot` |
| 18/12/2026 | Une réponse faite avec des outils porte, au-dessus de son texte, un bilan replié : chaque outil appelé par l'étape qu'il déclare, et ce qui a échoué ou a été refusé — jamais le message technique d'une panne. Une réponse sans outil n'en a pas. L'étape en cours garde ses trois points, sans icône par outil (à revoir par Arnaud). | `ChatPagesTest::testEachAnswerShowsTheToolsCalledToMakeItAndWhichOnesFailed`, `ToolFailureTest::testEveryFailureSentenceIsRecognisedAndAnOrdinaryResultIsNot` |
| 18/12/2026 | Une discussion qui n'a pas commencé dit ce que l'assistant peut faire ici et montre les pistes que l'application lui donne pour ce sujet ; une piste touchée part comme un message de la personne. | `ChatPagesTest::testAThreadNotYetStartedSaysWhatTheAssistantCanDoHereAndOffersTheOpeningsTheApplicationGives` |
| 18/12/2026 | Une question de l'assistant propose au plus quatre réponses courtes et distinctes, en boutons, et seulement tant qu'elle est la dernière réponse du fil ; la personne peut toujours écrire autre chose. | `ChatPagesTest::testAQuestionOfTheAssistantStaysInTheThreadAndOnlyTheLastOneOffersItsChoices`, `CommonToolsTest::testAQuestionOffersAtMostFourShortDistinctChoices` |
| 18/12/2026 | Un geste décidé reste dans le fil avec ce qu'il proposait et ce que la personne en a dit ; un message envoyé pendant qu'il attend vaut refus, et le fil le dit aussi. | `ChatPagesTest::testAGestureRefusedByANewMessageStaysInTheThreadWithWhatThePersonSaid`, `ChatTest::testAnAnswerWaitingForAGestureSurvivesAndResumesFromTheKeptThread`, `ChatTest::testANewMessageSentWhileAGestureWaitsRefusesIt` |
| 18/12/2026 | La liste à côté de la discussion range les fils par période de leur dernier échange : aujourd'hui, hier, les sept derniers jours, les trente derniers, plus ancien ; une période vide ne se montre pas. | `ChatViewTest::testTheThreadsAreGroupedByThePeriodOfTheirLastExchangeAndEmptyPeriodsAreLeftOut` |
| 18/12/2026 | La corbeille se regarde à part, sur la page de tous les fils, et ses fils se restaurent par lot — seulement ceux de la personne, et avec le jeton du formulaire. | `ChatPagesTest::testTrashedThreadsAreListedApartAndComeBackOnlyForTheirOwnerWithTheFormToken` |
| 18/12/2026 | Chaque réponse garde le tour qui l'a faite ; un lien « Voir les appels » y mène dans les pages de suivi, montré seulement à qui peut les ouvrir. | `ChatPagesTest::testAnAnswerKeepsItsRunAndLinksToItsCallsOnlyForWhoCanOpenTheFollowUpPages` |
| 17/12/2026 | Tout ce qui écrit demande le jeton du formulaire. | `ChatPagesTest::testEverythingThatWritesAsksForTheFormToken` |
| 17/12/2026 | Seules les images (JPEG, PNG, GIF, WebP) et les PDF se joignent, cinq au plus, de 10 Mo chacun. | `ChatPagesTest::testOnlyImagesAndPdfCanBeAttached` |
| 17/12/2026 | Une décision qui laisse un geste sans réponse est refusée avant que rien ne commence : le geste attend toujours. | `ChatPagesTest::testADecisionThatLeavesAGestureUndecidedIsRefusedBeforeAnythingStarts` |
| 17/12/2026 | Après avoir renommé ou jeté un fil, on revient à la page d'où vient le formulaire, jamais à une adresse d'un autre site. | `ChatPagesTest::testRenamingAndTrashingGoBackToThePageTheFormCameFrom` |

## Les fonctions qui se coupent

| Date | Règle | Test |
|---|---|---|
| 18/12/2026 | Une fonction qui peut se couper a, pour l'admin, trois réglages : désactivée, toujours activée, ou au choix de la personne, qui a alors son propre interrupteur. (Choix d'Arnaud.) | à écrire avec la première fonction réglable |

## Les pages de suivi

| Date | Règle | Test |
|---|---|---|
| 18/12/2026 | Les pages de suivi restent fermées tant que la sécurité de l'application n'accorde pas le droit qu'elle a nommé (`ROLE_ADMIN` par défaut) ; seule une application qui écrit `role: null` les garde elle-même. | `AdminPagesTest::testThePagesStayClosedUntilTheApplicationGrantsTheRoleItNamed` |
| 18/12/2026 | La page des appels se lit aussi par réponse : une ligne par réponse de l'assistant, ses appels comptés, leur durée et leur coût additionnés ; un appel hors réponse n'y compte pas. | `AdminPagesTest::testTheCallsCanBeListedByAnswerWithTheirCallsAddedUp` |
| 18/12/2026 | La page d'un appel dit quelle version des réglages l'a servi : la dernière enregistrée avant lui. | `AdminPagesTest::testACallSaysWhichVersionOfTheSettingsServedIt` |
| 18/12/2026 | Un réglage changé à l'écran crée une version nouvelle qui dit qui l'a faite, et sert dès l'appel suivant. | `AdminPagesTest::testSettingsChangedOnScreenServeFromTheNextCallAsANewVersionThatSaysWhoSavedIt` |
| 18/12/2026 | Un réglage qui laisserait un appel sans modèle, ou un document illisible, est refusé à l'écran en nommant la faute, et rien n'est enregistré. | `AdminPagesTest::testSettingsThatWouldLeaveACallWithoutAModelAreRefusedOnScreenAndNothingIsSaved` |
| 18/12/2026 | Revenir à une version passée l'enregistre à nouveau : rien ne s'efface. | `AdminPagesTest::testGoingBackToAPastVersionSavesItAgainWithoutErasingAnything` |
| 18/12/2026 | Tout ce qui écrit dans les pages de suivi demande le jeton du formulaire. | `AdminPagesTest::testEverythingThatWritesOnTheseScreensAsksForTheFormToken` |
| 18/12/2026 | Un usage écrit `partie.type` se compte aussi sous sa partie : les dépenses se lisent par partie de l'application dès qu'un appel de la période en porte une. | `CallGroupTest::testAPurposeWrittenWithADotIsCountedUnderItsPartOfTheApplication`, `AdminPagesTest::testSpendingIsBrokenDownByModelPartOfTheApplicationPurposeAccountAndReason` |
| 18/12/2026 | La page des outils ne montre que l'effet qu'un outil déclare : un outil qui ne dit rien n'est présenté ni comme destructeur ni comme inoffensif. | `AdminPagesTest::testTheToolsPageShowsWhatTheModelReadsAndOnlyTheEffectEachToolDeclares` |

## Les traces

| Date | Règle | Test |
|---|---|---|
| 18/12/2026 | Le contenu d'un appel (consigne, messages, outils, réponse, échange brut) ne va jamais dans le journal, mais dans une table de traces à part, reliée à sa ligne. | `TraceTest::testEveryCallLeavesATraceOfWhatLeftAndWhatCameBackUnderItsLineInTheLog` |
| 18/12/2026 | Les traces s'écrivent en développement, et restent coupées en production tant que l'application ne les allume pas. | `AdminPagesTest::testTracesAreWrittenInDevelopmentAndStayOffInProductionUnlessTheApplicationSwitchesThemOn` |
| 18/12/2026 | Une trace masque les secrets et ne garde d'un fichier que sa taille. | `TraceTest::testATraceMasksSecretsAndKeepsOnlyTheSizeOfAFile` |
| 18/12/2026 | L'échange brut ne relève jamais les en-têtes HTTP, où sont les clés. | `TraceTest::testTheRawExchangeComesFromATracedHttpClientWithoutItsHeadersNorTheBytesOfItsFiles` |
| 18/12/2026 | Une trace s'efface d'elle-même après le nombre de jours que l'application garde (7 par défaut). | `TraceTest::testATraceIsErasedOnceItIsOlderThanTheDaysItIsKept` |
| 18/12/2026 | Toutes les traces s'effacent d'un bouton, après confirmation, et le journal des appels reste. | `AdminPagesTest::testErasingTheTracesKeepsTheCallLogAndAsksForTheFormToken` |
| 18/12/2026 | Une trace qui ne peut pas s'écrire n'arrête jamais l'appel. | `TraceTest::testATraceThatCannotBeWrittenNeverStopsTheCall` |
| 18/12/2026 | La page de trace d'un appel suit le droit des pages de suivi (`ROLE_ADMIN` par défaut). | `AdminPagesTest::testThePagesStayClosedUntilTheApplicationGrantsTheRoleItNamed` |

## Les tables

| Date | Règle | Test |
|---|---|---|
| 17/12/2026 | Les tables du paquet sont décrites à Doctrine : les migrations de l'application les créent, sa validation du schéma les contrôle. | `BundleTest::testTheTablesAreDescribedToDoctrineAndPassItsValidation` |
