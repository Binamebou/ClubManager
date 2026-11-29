<?php
session_start();
error_reporting(0);
include('../includes/dbconnection.php');
include('../includes/dbconstants.php');
require_once('../includes/mailer.php');
if (!$_SESSION['userId']) {
    header('location:logout.php');
} else if (!($_SESSION['ROLE_ADMIN'] || $_SESSION['ROLE_MAILING'])) {
    header('location:dashboard.php');
} else {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])) {
        // post_max_size exceeded: PHP drops the whole request body
        echo "<script>alert(" . json_encode("La taille totale des pièces jointes est trop importante. Aucun e-mail n'a été envoyé.") . ");</script>";
    } else if (isset($_POST['submit'])) {

        $reply = $_POST['respond'];
        $subject = $_POST['subject'];
        $message = $_POST['message'];

        $audiences = ['ALL' => null, 'INSTRUCTOR' => 'INSTRUCTOR', 'ADMIN' => 'ADMIN'];
        $role = $audiences[$_POST['audience'] ?? 'ALL'] ?? null;

        $sql = "SELECT Email from myclub_member m where Mailing = 1";
        if (!$_POST['inactive']) {
            $sql .= " and active = 1";
        }
        if ($role) {
            $sql .= " and exists (select 1 from myclub_rights r where r.member_id = m.ID and r.role_id = :role)";
        }
        $query = $dbh->prepare($sql);
        if ($role) {
            $query->bindParam(':role', $role, PDO::PARAM_STR);
        }
        $query->execute();
        $results = $query->fetchAll(PDO::FETCH_OBJ);

        $upload = $results ? Mailer::storeUploadedAttachments($_FILES['attachments'] ?? []) : null;
        if (!$results) {
            echo "<script>alert(" . json_encode("Aucun destinataire : aucun membre de ce groupe n'accepte de recevoir les e-mails du club. Aucun e-mail n'a été envoyé.") . ");</script>";
        } else if (isset($upload['error'])) {
            echo "<script>alert(" . json_encode($upload['error'] . " Aucun e-mail n'a été envoyé.") . ");</script>";
        } else {
            $mailer = new Mailer($dbh);
            $queued = 0;
            foreach ($results as $row) {
                if ($mailer->queue($row->Email, $subject, $message, $reply, $upload['attachments'])) {
                    $queued++;
                }
            }
            $sent = $mailer->processQueue();
            $pending = $mailer->pendingCount();
            $info = "$queued e-mail(s) préparé(s), $sent envoyé(s) maintenant.";
            if ($pending > 0) {
                $info .= " $pending restant(s) seront envoyés automatiquement dans les prochaines heures (limite OVH).";
            }
            echo "<script>alert(" . json_encode($info) . ");</script>";
        }
    }

    ?>
    <!DOCTYPE HTML>
    <html>
    <head>
        <?php include('includes/head.php'); ?>

        <script src="js/nicEdit-latest.js" type="text/javascript"></script>
        <script type="text/javascript">bkLib.onDomLoaded(nicEditors.allTextAreas);</script>

    </head>
    <body>
    <div class="page-container">
        <!--/content-inner-->
        <div class="left-content">
            <div class="inner-content">

                <?php include_once('includes/header.php'); ?>
                <!--//outer-wp-->
                <div class="outter-wp">
                    <!--/sub-heard-part-->
                    <div class="sub-heard-part">
                        <ol class="breadcrumb m-b-0">
                            <li><a href="dashboard.php">Accueil</a></li>
                            <li class="active">Emails</li>
                        </ol>
                    </div>
                    <!--/sub-heard-part-->
                    <!--/forms-->
                    <div class="forms-main">
                        <h2 class="inner-tittle">Envoyer un mail aux membres</h2>
                        <div class="graph-form">
                            <div class="form-body">
                                <form action="" method="post" enctype="multipart/form-data" id="mail-form">

                                    <div class="form-group">
                                        <label for="audience">Destinataires</label>
                                        <select id="audience" name="audience" class="form-control" style="padding: unset;">
                                            <option value="ALL" selected>Tous les membres</option>
                                            <option value="INSTRUCTOR">Moniteurs</option>
                                            <option value="ADMIN">Administrateurs</option>
                                        </select>
                                    </div>

                                    <div class="form-group">
                                        <input id='inactive' type="checkbox" name="inactive" value="inactive"/>
                                        <label for="inactive">Envoyer aussi aux membres archivés</label>
                                    </div>

                                    <div class="form-group">
                                        <label for="respond">Adresse de réponse</label>
                                        <input type="email" name="respond" value="<?php echo $constants['MAIL_RESPOND_TO'] ?>" class="form-control" required='true' />
                                    </div>

                                    <div class="form-group">
                                        <label for="subject">Sujet</label>
                                        <input type="text" name="subject" value="" class="form-control" required='true' />
                                    </div>

                                    <div class="form-group">
                                        <label for="message">Message</label>
                                        <textarea id="editor"  name="message" value="" class="form-control" rows="10" ><?php echo $constants['MAIL_DEFAULT_CONTENT'] ?></textarea>
                                    </div>

                                    <div class="form-group">
                                        <input type="file" id="file-picker" multiple style="display: none;" />
                                        <input type="file" id="attachments" name="attachments[]" multiple style="display: none;" />
                                        <button type="button" class="btn btn-default" id="attach-button">
                                            <i class="fa fa-paperclip"></i> Attacher des fichiers
                                        </button>
                                        <small class="text-muted">
                                            Maximum <?php echo Mailer::formatSize(MAIL_ATTACHMENT_MAX_FILE); ?> par fichier,
                                            <?php echo Mailer::formatSize(MAIL_ATTACHMENT_MAX_TOTAL); ?> au total.
                                        </small>
                                        <p class="help-block">
                                            <i class="fa fa-info-circle"></i>
                                            Pour les fichiers volumineux (photos, vidéos, documents lourds), préférez un lien de téléchargement
                                            (Google Drive, OneDrive, WeTransfer…) dans le message : l'e-mail arrivera plus vite et ne risquera pas d'être bloqué.
                                        </p>
                                        <ul id="attachment-list" class="list-group" style="margin-top: 10px;"></ul>
                                        <div id="attachment-warning" class="alert alert-warning" style="display: none;"></div>
                                    </div>

                                    <button type="submit" class="btn btn-default" name="submit" id="submit">Envoyer</button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
        <?php include_once('includes/sidebar.php'); ?>
        <div class="clearfix"></div>
    </div>
    <script>

        $(document).ready(function () {
            $(":input").inputmask();
        });

        var maxFileSize = <?php echo MAIL_ATTACHMENT_MAX_FILE; ?>;
        var maxTotalSize = <?php echo MAIL_ATTACHMENT_MAX_TOTAL; ?>;
        var selectedFiles = [];

        function formatSize(bytes) {
            return bytes >= 1048576 ? (bytes / 1048576).toFixed(1).replace('.', ',') + ' Mo' : Math.max(1, Math.round(bytes / 1024)) + ' Ko';
        }

        function renderAttachments() {
            var list = $("#attachment-list").empty();
            var total = 0;
            var warnings = [];
            selectedFiles.forEach(function (file, index) {
                total += file.size;
                var tooBig = file.size > maxFileSize;
                if (tooBig) {
                    warnings.push('Le fichier "' + file.name + '" dépasse ' + formatSize(maxFileSize) + '.');
                }
                var item = $('<li class="list-group-item"></li>').toggleClass('list-group-item-danger', tooBig);
                item.append($('<i class="fa fa-file-o"></i>'), ' ', $('<span></span>').text(file.name),
                    ' ', $('<small class="text-muted"></small>').text('(' + formatSize(file.size) + ')'));
                item.append($('<button type="button" class="close" title="Retirer">&times;</button>').click(function () {
                    selectedFiles.splice(index, 1);
                    renderAttachments();
                }));
                list.append(item);
            });
            if (total > maxTotalSize) {
                warnings.push('La taille totale (' + formatSize(total) + ') dépasse ' + formatSize(maxTotalSize) + '.');
            }
            if (warnings.length > 0) {
                warnings.push('Retirez ces fichiers et ajoutez plutôt un lien de téléchargement dans le message.');
            }
            $("#attachment-warning").html(warnings.map(function (w) { return $('<div></div>').text(w).html(); }).join('<br />'))
                .toggle(warnings.length > 0);
            $("#submit").prop('disabled', warnings.length > 0);
        }

        $("#attach-button").click(function () {
            $("#file-picker").val('').click();
        });

        $("#file-picker").change(function () {
            Array.prototype.forEach.call(this.files, function (file) {
                var duplicate = selectedFiles.some(function (f) {
                    return f.name === file.name && f.size === file.size;
                });
                if (!duplicate) {
                    selectedFiles.push(file);
                }
            });
            renderAttachments();
        });

        $("#mail-form").submit(function () {
            var transfer = new DataTransfer();
            selectedFiles.forEach(function (file) {
                transfer.items.add(file);
            });
            document.getElementById('attachments').files = transfer.files;
        });

        var toggle = true;

        $(".sidebar-icon").click(function () {
            if (toggle) {
                $(".page-container").addClass("sidebar-collapsed").removeClass("sidebar-collapsed-back");
                $("#menu span").css({"position": "absolute"});
            } else {
                $(".page-container").removeClass("sidebar-collapsed").addClass("sidebar-collapsed-back");
                setTimeout(function () {
                    $("#menu span").css({"position": "relative"});
                }, 400);
            }

            toggle = !toggle;
        });
    </script>
    <!--js -->
    <script src="js/jquery.nicescroll.js"></script>
    <script src="js/scripts.js"></script>

    <!-- Bootstrap Core JavaScript -->
    <script src="js/bootstrap.min.js"></script>
    </body>
    </html>
<?php } ?>
